<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\JournalEntries\JournalNumber;
use Modules\Users\Models\Tenant;
use Tests\Support\CreatesAccountingPeriods;
use Tests\Support\InterleavesPostgresRequests;
use Tests\TestCase;

final class JournalPostingConcurrencyTest extends TestCase
{
    use CreatesAccountingPeriods, InterleavesPostgresRequests;

    public function test_an_operator_cannot_post_void_or_overwrite_a_draft_after_waiting_for_a_same_amount_edit(): void
    {
        $this->startPostgresRace();
        $owner = User::factory()->create(['company_id' => null]);
        $tenant = Tenant::create([
            'name' => 'Journal Race', 'slug' => 'journal-race', 'status' => 'active',
            'owner_user_id' => $owner->id, 'timezone' => 'UTC',
        ]);
        $owner->forceFill(['company_id' => $tenant->id])->save();
        $this->actingAs($owner);
        $this->openPeriod($tenant, '2026-04-01');
        $scope = ['company_id' => $tenant->id, 'status' => 'active'];
        $asset = $scope + ['type' => 'asset', 'is_posting' => true];
        $payload = [
            'journalNumberId' => JournalNumber::create($scope + ['prefix' => 'JE', 'name' => 'General', 'reset_interval' => 'yearly'])->id,
            'fundSourceId' => FundSource::create($scope + ['name' => 'Operating'])->id,
            'type' => 'general', 'date' => '2026-04-01', 'status' => 'draft',
            'journalItems' => [
                ['accountId' => Account::create($asset + ['name' => 'Cash', 'code' => '1000'])->id, 'debit' => '10.00'],
                ['accountId' => Account::create($asset + ['name' => 'Bank', 'code' => '1100'])->id, 'credit' => '10.00'],
            ],
        ];
        $path = '/api/v1/journal-entries';
        $id = $this->postJson($path, $payload)->assertCreated()->json('data.id');
        $path .= '/'.$id;
        foreach (['/post', '/void', ''] as $index => $action) {
            $version = $this->getJson($path)->assertOk()->json('data.version');
            $result = $this->requestWaitingFor(
                $owner, 'PATCH', $path.$action, $action === '' ? $payload : [],
                ['X-Journal-Version' => $version, 'Idempotency-Key' => 'journal-race-'.$index], 'journal_entries',
                fn () => JournalEntry::lockForUpdate()->findOrFail($id),
                function () use ($payload, $index, $path, $version) {
                    $payload['journalItems'][0]['description'] = "Changed by operator $index";
                    $this->patchJson($path, $payload, ['X-Journal-Version' => $version])->assertOk();
                }
            );
            $this->assertSame(409, $result['status'], json_encode($result['json']));
            $this->assertStringContainsString('changed', $result['json']['message']);
            $this->assertDatabaseHas('journal_entries', ['id' => $id, 'status' => 'draft', 'amount' => 10]);
            $this->assertDatabaseHas('journal_items', ['journal_entry_id' => $id, 'description' => "Changed by operator $index"]);
            $this->assertDatabaseCount('financial_command_receipts', 0);
        }
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'journal_entry.updated')->count());
        $version = $this->getJson($path)->json('data.version');
        $this->patchJson($path.'/post', [], ['X-Journal-Version' => $version])->assertOk();
    }
}
