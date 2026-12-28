<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Users\Models\Company;
use Tests\Support\InterleavesPostgresRequests;
use Tests\TestCase;

final class LedgerCurrencyConcurrencyTest extends TestCase
{
    use InterleavesPostgresRequests;

    private const URL = '/api/v1/accounting/ledger-currency';

    private const BODY = ['code' => 'PHP', 'confirmed' => true, 'qualified_review' => true];

    private User $owner;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startPostgresRace();
        $this->owner = User::factory()->create();
        $this->company = Company::create([
            'name' => 'Confirmation Race', 'slug' => 'race', 'owner_user_id' => $this->owner->id,
        ]);
        $this->owner->update(['company_id' => $this->company->id]);
        $this->actingAs($this->owner);
    }

    private function headers(): array
    {
        return [
            'Content-Type' => 'application/json', 'X-Actor-ID' => (string) $this->owner->id,
            'X-Company-ID' => $this->company->id,
            'X-Ledger-Version' => $this->getJson(self::URL)->assertOk()->json('data.version'),
        ];
    }

    private function draft(): JournalEntry
    {
        $scope = ['company_id' => $this->company->id];

        return JournalEntry::create($scope + [
            'prefix' => 'JE', 'entry_number' => 1, 'entry_date' => '2026-01-10', 'type' => 'general',
            'amount' => '100.25', 'status' => 'draft',
            'fund_source_id' => FundSource::create($scope + ['name' => 'Operations', 'status' => 'active'])->id,
        ]);
    }

    public function test_new_uncommitted_header_is_detected_after_waiting_for_company_fk(): void
    {
        $result = $this->requestWaitingFor(
            $this->owner, 'PATCH', self::URL, self::BODY, $this->headers(), 'tenants',
            fn () => $this->draft(),
            // Journal audit FK checks must not deadlock with the confirming actor lock.
            fn () => User::query()->lock('for key share')->findOrFail($this->owner->id),
        );
        $this->assertSame(409, $result['status'], json_encode($result['json']));
        $this->assertDatabaseCount('ledger_currencies', 0);
    }

    public function test_waiting_confirmation_rechecks_a_same_count_line_edit(): void
    {
        $entry = $this->draft();
        $line = $entry->journalItems()->create([
            'account_id' => Account::factory()->create(['company_id' => $this->company->id])->id,
            'type' => 'debit', 'amount' => '100.25',
        ]);
        $result = $this->requestWaitingFor(
            $this->owner, 'PATCH', self::URL, self::BODY, $this->headers(), 'journal_entries',
            fn () => JournalEntry::lockForUpdate()->findOrFail($entry->id),
            fn () => DB::table('journal_items')->where('id', $line->id)->update(['description' => 'Correction']),
        );
        $this->assertSame(409, $result['status'], json_encode($result['json']));
        $this->assertDatabaseCount('ledger_currencies', 0);
    }

    public function test_waiting_confirmation_rechecks_current_ownership(): void
    {
        $newOwner = User::factory()->create();
        $result = $this->requestWaitingFor(
            $this->owner, 'PATCH', self::URL, self::BODY, $this->headers(), 'tenants',
            fn () => Company::lockForUpdate()->findOrFail($this->company->id),
            fn () => $this->company->update(['owner_user_id' => $newOwner->id]),
        );
        $this->assertSame(403, $result['status'], json_encode($result['json']));
        $this->assertDatabaseCount('ledger_currencies', 0);
    }

    public function test_concurrent_identical_reviews_write_only_one_declaration_and_audit(): void
    {
        $headers = $this->headers();
        $result = $this->requestWaitingFor(
            $this->owner, 'PATCH', self::URL, self::BODY, $headers, 'users',
            fn () => $this->patchJson(self::URL, self::BODY, $headers)->assertOk(),
        );
        $this->assertSame(200, $result['status'], json_encode($result['json']));
        $this->assertSame('PHP', $result['json']['data']['code']);
        $this->assertDatabaseCount('ledger_currencies', 1);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'ledger_currency.confirmed')->count());
    }
}
