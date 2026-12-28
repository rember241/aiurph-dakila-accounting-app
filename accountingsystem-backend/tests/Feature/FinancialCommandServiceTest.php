<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FinancialCommands\FinancialCommandService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class FinancialCommandServiceTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 'b3193807-3321-4636-b93f-391ff086f329';

    private const KEY = 'client-key:123';

    private function command(string $company = self::COMPANY, int $actor = 1, ?string $key = self::KEY): Request
    {
        $request = Request::create('/', 'POST');
        $request->attributes->set('company_id', $company);
        $request->setUserResolver(fn () => (new User)->forceFill(['id' => $actor]));
        if ($key !== null) {
            $request->headers->set('Idempotency-Key', $key);
        }

        return $request;
    }

    public function test_lost_reply_replays_exact_json_after_map_reordering_without_storing_plaintext(): void
    {
        $service = new FinancialCommandService;
        $payload = ['id' => 4, 'line' => ['amount' => '123.45', 'memo' => 'private input']];
        $original = $service->run($this->command(), 'issue', $payload,
            fn () => response()->json(['name' => 'private output', 'total' => '123.45'], 201));

        $replay = $service->run($this->command(), 'issue', [
            'line' => array_reverse($payload['line']), 'id' => 4,
        ], fn () => self::fail('Executed twice'));

        self::assertSame(201, $replay->getStatusCode());
        self::assertSame($original->getContent(), $replay->getContent());
        $stored = json_encode(DB::table('financial_command_receipts')->sole(), JSON_THROW_ON_ERROR);
        foreach ([self::KEY, 'private input', 'private output', '123.45'] as $value) {
            self::assertStringNotContainsString($value, $stored);
        }
    }

    private function assertReplayUnavailable(): void
    {
        $receipts = DB::table('financial_command_receipts');
        $before = $receipts->sole();
        $response = (new FinancialCommandService)->run($this->command(), 'issue', [],
            fn () => self::fail('Repeated a committed write'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame([
            'code' => 'financial_command_replay_unavailable',
            'message' => 'The saved result is unavailable. Keep the same idempotency key and verify the transaction in the register before any new attempt.',
        ], $response->getData(true));
        self::assertEquals($before, $receipts->sole());
    }

    public function test_unreadable_receipts_still_reserve_the_command_key(): void
    {
        (new FinancialCommandService)->run($this->command(), 'issue', [], fn () => response()->json(['private' => true]));
        $receipts = DB::table('financial_command_receipts');
        $result = json_decode(Crypt::decryptString($receipts->value('encrypted_result')), true, flags: JSON_THROW_ON_ERROR);
        $result['body'] = 'invalid JSON';
        foreach ([null, 'corrupt', Crypt::encryptString('{'), Crypt::encryptString('{}'),
            Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR))] as $unreadable) {
            $receipts->update(['encrypted_result' => $unreadable]);
            $this->assertReplayUnavailable();
        }
    }

    public function test_wrong_key_blocks_replay_until_historical_key_is_restored(): void
    {
        $service = new FinancialCommandService;
        $historical = random_bytes(32);
        Crypt::swap(new Encrypter($historical, 'aes-256-cbc'));
        $original = $service->run($this->command(), 'issue', [], fn () => response()->json(['private' => true], 201));

        $current = new Encrypter(random_bytes(32), 'aes-256-cbc');
        Crypt::swap($current);
        $this->assertReplayUnavailable();

        $current->previousKeys([$historical]);
        $replay = $service->run($this->command(), 'issue', [], fn () => self::fail('Repeated a committed write'));
        self::assertSame(201, $replay->getStatusCode());
        self::assertSame($original->getContent(), $replay->getContent());
        $this->assertDatabaseCount('financial_command_receipts', 1);
    }

    public function test_decryption_failure_inside_perform_is_not_a_replay_error(): void
    {
        $this->expectException(DecryptException::class);
        (new FinancialCommandService)->run($this->command(), 'issue', [], fn () => throw new DecryptException);
    }

    public function test_changed_actor_operation_resource_or_list_order_conflicts_but_company_and_key_are_independent(): void
    {
        $service = new FinancialCommandService;
        $payload = ['id' => 5, 'lines' => [1, 2]];
        $service->run($this->command(), 'post', $payload, fn () => response()->json(['id' => 99]));
        foreach ([
            [$this->command(actor: 2), 'post', $payload],
            [$this->command(), 'void', $payload],
            [$this->command(), 'post', ['id' => 6, 'lines' => [1, 2]]],
            [$this->command(), 'post', ['id' => 5, 'lines' => [2, 1]]],
        ] as [$request, $operation, $data]) {
            $result = $service->run($request, $operation, $data, fn () => self::fail('Conflict executed'));
            self::assertSame(409, $result->getStatusCode());
            self::assertStringNotContainsString('99', $result->getContent());
        }

        foreach ([$this->command(key: 'another'), $this->command('c75cd042-9c74-4d52-a379-2790883035ad')] as $request) {
            $result = $service->run($request, 'post', $payload, fn () => response()->json(['id' => 7]));
            self::assertSame(7, $result->getData()->id);
        }
        $this->assertDatabaseCount('financial_command_receipts', 3);
    }

    public function test_stale_tab_after_signing_in_as_a_different_operator_cannot_execute_even_a_new_request(): void
    {
        $service = new FinancialCommandService;
        $request = $this->command(actor: 2);
        foreach (['1', '', ['1', '2']] as $stale) {
            $request->headers->set('X-Actor-ID', $stale);
            $result = $service->run($request, 'post', [], fn () => self::fail('Stale tab executed'));
            self::assertSame(409, $result->getStatusCode());
        }
        $this->assertDatabaseCount('financial_command_receipts', 0);
        $request->headers->set('X-Actor-ID', '2');
        self::assertSame(201, $service->run($request, 'post', [], fn () => response()->json([], 201))->getStatusCode());
        $this->assertDatabaseCount('financial_command_receipts', 1);
    }

    public function test_marked_writes_and_replays_require_single_matching_actor_and_company_assertions(): void
    {
        $service = new FinancialCommandService;
        $request = $this->command();
        $request->headers->set('X-Browser-Session', '1');
        $identity = ['X-Actor-ID' => '1', 'X-Company-ID' => self::COMPANY];
        $request->headers->add($identity);
        foreach ([0, 1] as $count) {
            foreach ($identity as $header => $value) {
                foreach ([null, $header === 'X-Actor-ID' ? '2' : 'c75cd042-9c74-4d52-a379-2790883035ad', [$value, $value]] as $invalid) {
                    $bad = clone $request;
                    $bad->headers->remove($header);
                    if ($invalid !== null) {
                        $bad->headers->set($header, $invalid);
                    }
                    $response = $service->run($bad, 'post', [], fn () => self::fail('Invalid identity executed'));
                    self::assertSame(409, $response->getStatusCode());
                    self::assertSame('1', $response->headers->get('X-Session-Changed'));
                    $this->assertDatabaseCount('financial_command_receipts', $count);
                }
            }
            $response = $service->run($request, 'post', [], function () use ($count) {
                self::assertSame(0, $count);

                return response()->json([], 201);
            });
            self::assertSame(201, $response->getStatusCode());
        }
    }

    public function test_audit_exception_and_returned_errors_roll_back_writes_and_allow_explicit_resubmission(): void
    {
        $service = new FinancialCommandService;
        $calls = 0;
        try {
            $service->run($this->command(), 'post', [], function () use (&$calls) {
                $calls++;
                User::factory()->create();
                throw new RuntimeException('Audit failed');
            });
            self::fail('Expected audit failure');
        } catch (RuntimeException $e) {
            self::assertSame('Audit failed', $e->getMessage());
        }
        self::assertSame(1, $calls);
        $this->assertDatabaseCount('financial_command_receipts', 0);
        $error = $service->run($this->command(), 'post', [], function () {
            User::factory()->create();

            return response()->json(['message' => 'Rejected'], 422);
        });
        self::assertSame(422, $error->getStatusCode());
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('financial_command_receipts', 0);
        $service->run($this->command(), 'post', [], fn () => response()->json(['ok' => true]));
        $this->assertDatabaseCount('financial_command_receipts', 1);
    }

    public function test_absent_header_preserves_existing_behavior_and_invalid_headers_are_rejected(): void
    {
        $service = new FinancialCommandService;
        foreach ([1, 2] as $id) {
            $result = $service->run($this->command(key: null), 'post', [], fn () => response()->json(['id' => $id]));
            self::assertSame($id, $result->getData()->id);
        }
        foreach (['', 'a b', str_repeat('a', 129), ['a', 'b']] as $invalid) {
            $request = $this->command();
            $request->headers->set('Idempotency-Key', $invalid);
            try {
                $service->run($request, 'post', [], fn () => self::fail('Invalid key executed'));
                self::fail('Invalid key accepted');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('Idempotency-Key', $e->errors());
            }
        }
        $this->assertDatabaseCount('financial_command_receipts', 0);
    }

    public function test_browser_and_migrated_clients_cannot_silently_drop_their_retry_key(): void
    {
        $service = new FinancialCommandService;
        foreach (['browser', 'migrated'] as $client) {
            $request = $this->command(key: null);
            if ($client === 'browser') {
                $request->headers->set('X-Browser-Session', '1');
            } else {
                config(['financial_commands.require_keys' => true]);
            }
            $request->headers->set('X-Request-ID', 'audit-only');
            try {
                $service->run($request, 'post', [], fn () => self::fail("Unprotected $client write"));
                self::fail('Missing command key accepted');
            } catch (ValidationException $error) {
                self::assertArrayHasKey('Idempotency-Key', $error->errors());
            }
        }
        $this->assertDatabaseCount('financial_command_receipts', 0);
    }

    public function test_cookie_bearing_response_cannot_be_saved(): void
    {
        $this->expectException(LogicException::class);
        (new FinancialCommandService)->run($this->command(), 'post', [],
            fn () => response()->json([])->cookie('session', 'value'));
    }
}
