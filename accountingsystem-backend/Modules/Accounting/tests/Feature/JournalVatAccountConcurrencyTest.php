<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Database\Seeders\CoaAccountTypeSeeder;
use Modules\Accounting\Database\Seeders\CoaDetailTypeSeeder;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalNumber;
use Modules\Accounting\Models\Taxes\Tax;
use Modules\Users\Models\Tenant;
use Tests\Support\CreatesAccountingPeriods;
use Tests\Support\InterleavesPostgresRequests;
use Tests\TestCase;

final class JournalVatAccountConcurrencyTest extends TestCase
{
    use CreatesAccountingPeriods, InterleavesPostgresRequests;

    // Fixed UUIDs make the PostgreSQL account order expense A, VAT B, bank C.
    private const EXPENSE = '10000000-0000-4000-8000-000000000001';

    private const VAT = '20000000-0000-4000-8000-000000000002';

    private const BANK = '30000000-0000-4000-8000-000000000003';

    private User $owner;

    private Tax $tax;

    private array $payload;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startPostgresRace();
        $this->seed([CoaAccountTypeSeeder::class, CoaDetailTypeSeeder::class]);
        $this->owner = User::factory()->create(['company_id' => null]);
        $company = Tenant::create([
            'name' => 'VAT Race', 'slug' => 'vat-race', 'status' => 'active',
            'owner_user_id' => $this->owner->id, 'timezone' => 'UTC',
        ]);
        $this->owner->forceFill(['company_id' => $company->id])->save();
        $this->actingAs($this->owner);
        $this->openPeriod($company, '2026-04-01');
        $scope = ['company_id' => $company->id, 'status' => 'active'];
        $posting = $scope + ['tenant_id' => $company->id, 'is_posting' => true, 'is_contra' => false];
        (new Account)->forceFill($posting + [
            'id' => self::EXPENSE, 'type' => 'expense', 'code' => '5100', 'name' => 'Office supplies',
        ])->save();
        foreach ([
            [self::VAT, '1510', 'Input VAT', 'prepayments-and-other-current-assets'],
            [self::BANK, '1100', 'Operating bank', 'bank-accounts'],
        ] as [$id, $code, $name, $classification]) {
            $detail = DB::table('detail_types')->where('code', $classification)->sole();
            (new Account)->forceFill($posting + [
                'id' => $id, 'type' => 'asset', 'code' => $code, 'name' => $name,
                'account_type_id' => $detail->account_type_id, 'detail_type_id' => $detail->id,
            ])->save();
        }
        $this->tax = new Tax;
        $this->tax->forceFill($scope + ['name' => 'Input VAT 12%', 'rate' => 12, 'journal_input_vat' => true, 'is_used' => false])->save();
        $this->payload = [
            'journalNumberId' => JournalNumber::create($scope + ['prefix' => 'JE', 'name' => 'Manual', 'reset_interval' => 'yearly'])->id,
            'fundSourceId' => FundSource::create($scope + ['name' => 'Operating'])->id,
            'type' => 'general', 'date' => '2026-04-01', 'status' => 'posted',
            'journalItems' => [
                ['accountId' => self::EXPENSE, 'taxId' => $this->tax->id, 'debit' => '100.00'],
                ['accountId' => self::BANK, 'credit' => '112.00'],
            ],
        ];
    }

    private function postWhileExpenseIsLocked(bool $renameVat = false): array
    {
        return $this->requestWaitingFor(
            $this->owner, 'POST', '/api/v1/journal-entries', $this->payload,
            ['Content-Type' => 'application/json', 'Idempotency-Key' => 'vat-lock-order'], 'accounts',
            fn () => DB::table('accounts')->where('id', self::EXPENSE)->lockForUpdate()->sole(),
            function () use ($renameVat) {
                // The helper has confirmed the worker is waiting on our only
                // account lock (A). A premature share lock on B fails NOWAIT
                // immediately instead of relying on deadlock detection or retries.
                $vat = DB::table('accounts')->where('id', self::VAT)->lock('for update nowait')->sole();
                $this->assertSame('Input VAT', $vat->name);
                if ($renameVat) {
                    // Keep the account active and posting. Only its eligibility
                    // as Input VAT under the prepayments classification changes.
                    $this->assertSame(1, DB::table('accounts')->where('id', self::VAT)->update(['name' => 'Prepaid insurance']));
                }
            }
        );
    }

    public function test_generated_vat_does_not_lock_the_higher_account_before_the_lower_expense(): void
    {
        $result = $this->postWhileExpenseIsLocked();
        $this->assertSame(201, $result['status'], json_encode($result));
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseHas('journal_entries', ['status' => 'posted', 'amount' => '112.00']);
        $this->assertDatabaseCount('journal_items', 3);
        $this->assertDatabaseHas('journal_items', ['account_id' => self::EXPENSE, 'tax_id' => $this->tax->id, 'type' => 'debit', 'amount' => '100.00']);
        $this->assertDatabaseHas('journal_items', ['account_id' => self::VAT, 'is_generated_input_vat' => true, 'type' => 'debit', 'amount' => '12.00']);
        $this->assertDatabaseHas('journal_items', ['account_id' => self::BANK, 'type' => 'credit', 'amount' => '112.00']);
        $this->assertTrue((bool) $this->tax->refresh()->is_used);
    }

    public function test_input_vat_eligibility_is_rechecked_after_waiting_for_the_account_set(): void
    {
        $result = $this->postWhileExpenseIsLocked(renameVat: true);
        $this->assertSame(422, $result['status'], json_encode($result));
        $this->assertArrayHasKey('journalItems', $result['json']['errors']);
        $this->assertDatabaseHas('accounts', ['id' => self::VAT, 'name' => 'Prepaid insurance', 'status' => 'active', 'is_posting' => true]);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('journal_items', 0);
        $this->assertDatabaseCount('financial_command_receipts', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'journal_entry.created']);
        $this->assertFalse((bool) $this->tax->refresh()->is_used);
    }

    public function test_tax_edit_waiting_for_the_first_post_preserves_the_historical_rate(): void
    {
        $result = $this->requestWaitingFor(
            $this->owner, 'PATCH', "/api/v1/taxes/{$this->tax->id}",
            ['name' => 'VAT', 'rate' => '15.00', 'status' => 'active', 'journalInputVat' => true],
            ['Content-Type' => 'application/json'], 'taxes',
            fn () => $this->postJson('/api/v1/journal-entries', $this->payload)->assertCreated()
        );
        $this->assertSame(201, $result['status'], json_encode($result));
        $this->assertSoftDeleted($this->tax);
        $this->assertDatabaseHas('taxes', ['id' => $this->tax->id, 'rate' => '12.00', 'is_used' => true]);
        $this->assertDatabaseHas('taxes', ['rate' => '15.00', 'deleted_at' => null]);
        $this->assertDatabaseHas('journal_items', ['tax_id' => $this->tax->id, 'amount' => '100.00']);
        $this->assertDatabaseHas('journal_items', ['is_generated_input_vat' => true, 'amount' => '12.00']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'tax.versioned']);
    }

    public function test_post_waiting_for_a_tax_edit_cannot_commit_the_old_total(): void
    {
        $result = $this->requestWaitingFor(
            $this->owner, 'POST', '/api/v1/journal-entries', $this->payload,
            ['Content-Type' => 'application/json', 'Idempotency-Key' => 'vat-rate-change'], 'taxes',
            fn () => $this->patchJson("/api/v1/taxes/{$this->tax->id}", [
                'name' => 'VAT', 'rate' => '15.00', 'status' => 'active', 'journalInputVat' => true,
            ])->assertOk()
        );
        $this->assertSame(422, $result['status'], json_encode($result));
        $this->assertArrayHasKey('journalItems', $result['json']['errors']);
        $this->assertDatabaseHas('taxes', ['id' => $this->tax->id, 'rate' => '15.00', 'is_used' => false]);
        $this->assertDatabaseHas('journal_numbers', ['starting_number' => 1, 'is_used' => false]);
        $this->assertDatabaseHas('fund_sources', ['is_used' => false]);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('journal_items', 0);
        $this->assertDatabaseCount('financial_command_receipts', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'journal_entry.created']);
    }
}
