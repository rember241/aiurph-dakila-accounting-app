<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\JournalEntries\JournalItem;
use Modules\Users\Models\Company;
use Modules\Users\Models\Role;
use Modules\Users\Models\TenantMembership;
use Tests\TestCase;

class FundSourceActivityApiTest extends TestCase
{
    use RefreshDatabase;

    private int $entryNumber = 0;

    public function test_csv_checks_selected_fund_and_all_account_totals_independent_of_the_line_page(): void
    {
        [$company, $headers] = $this->actingAsCompanyMember(['journal' => ['read']]);
        $this->withHeaders($headers);
        $fund = $this->fund($company, 'General');
        $other = $this->fund($company, 'Reserve');
        $cash = $this->account($company, '1000', 'Petty Cash', 'debit');
        $sales = $this->account($company, '4100', 'Sales', 'credit');
        $lines = [[$cash, 'debit', 1.01], [$sales, 'credit', 1.01]];
        $this->entry($company, $fund, '2026-02-01', 'posted', $lines);
        $url = "/api/v1/fund-sources/$fund->id/activity";
        $range = '?date_from=2026-02-01&date_to=2026-02-28';
        $csv = $url.'/accounts.csv'.$range;
        $version = $this->getJson($url.$range.'&per_page=5&page=2&line_account_id='.$cash->id)
            ->assertOk()->assertHeader('X-Report-Version')->headers->get('X-Report-Version');
        $expected = ['X-Report-Version' => $version];
        $this->entry($company, $other, '2026-02-01', 'posted', $lines);
        $this->entry($company, $fund, '2026-03-01', 'posted', $lines);
        $this->getJson($url.$range)->assertOk()->assertHeader('X-Report-Version', $version);
        $this->getJson($csv, $expected)->assertOk()->assertHeader('X-Report-Version', $version);
        $this->getJson("/api/v1/fund-sources/$other->id/activity/accounts.csv".$range, $expected)
            ->assertConflict()->assertHeaderMissing('Content-Disposition');
        $this->getJson($url.'/accounts.csv?date_from=2026-02-01&date_to=2026-02-25', $expected)
            ->assertConflict()->assertHeaderMissing('Content-Disposition');
        $fund->update(['name' => 'Renamed']);
        $this->getJson($csv, $expected)->assertConflict()->assertHeaderMissing('Content-Disposition');
        $this->getJson($csv)->assertOk()->assertDownload('fund-activity-by-account.csv');
    }

    public function test_period_accounts_reconcile_to_gl_and_export_all_pages_without_hidden_fields(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();
        $fund = $this->fund($company, '@Grant');
        $other = $this->fund($company, 'Other');
        $bank = $this->account($company, '+1100', " =SUM(1,2)\n\"Bank\"", 'debit');
        $income = $this->account($company, '4100', 'Income', 'credit');
        foreach ([
            ['2026-01-31', 'posted', 99], ['2026-02-01', 'posted', 10.01],
            ['2026-02-10', 'posted', 20.02], ['2026-02-28', 'posted', 30.03],
            ['2026-03-01', 'posted', 99], ['2026-02-05', 'draft', 99], ['2026-02-05', 'void', 99],
        ] as [$date, $status, $amount]) {
            $this->entry($company, $fund, $date, $status, [[$bank, 'debit', $amount], [$income, 'credit', $amount]]);
        }
        $this->entry($company, $other, '2026-02-01', 'posted', [[$bank, 'debit', 7], [$income, 'credit', 7]]);
        $this->withHeaders($headers);
        $url = "/api/v1/fund-sources/{$fund->id}/activity";
        $period = '?date_from=2026-02-01&date_to=2026-02-28';
        $summary = $this->getJson($url.$period.'&per_page=5&page=2')->assertOk()
            ->assertJsonCount(1, 'lines.data')->assertJsonPath('totals.lineCount', 6)
            ->assertJsonCount(2, 'accounts')->assertJsonPath('accounts.0.debit', '60.06')
            ->assertJsonPath('accounts.1.credit', '60.06')->json('accounts');
        $drill = $this->getJson($url.$period.'&line_account_id='.$bank->id)->assertOk()
            ->assertJsonPath('accounts', $summary)->assertJsonPath('lines.meta.total', 3)
            ->assertJsonPath('lines.data.0.date', '2026-02-01')->assertJsonPath('lines.data.2.date', '2026-02-28');
        $this->assertSame(['+1100'], array_values(array_unique(array_column($drill->json('lines.data'), 'accountCode'))));

        // GL is company-wide: compare both funds together, excluding opening balances.
        $otherRows = $this->getJson("/api/v1/fund-sources/{$other->id}/activity".$period)->assertOk()->json('accounts');
        $gl = $this->getJson('/api/v1/general-ledger/accounts?'.http_build_query([
            'startDate' => '2026-02-01', 'endDate' => '2026-02-28', 'accountIds' => [$bank->id, $income->id],
        ]))->assertOk()->assertJsonCount(2)->json();
        foreach ($gl as $row) {
            $parts = collect([...$summary, ...$otherRows])->where('id', $row['id']);
            foreach (['debit', 'credit'] as $side) {
                $this->assertSame(round($row[$side] * 100), round($parts->sum($side) * 100));
            }
        }

        $csv = $this->getJson($url.'/accounts.csv'.$period.'&per_page=5&page=2')
            ->assertOk()->assertDownload('fund-activity-by-account.csv')->streamedContent();
        $this->assertSame("Posted fund activity", str_getcsv(strtok($csv, "\r"), ',', '"', '')[0]);
        $file = fopen('php://memory', 'w+');
        fwrite($file, $csv);
        rewind($file);
        fgetcsv($file, null, ',', '"', '');
        $review = 'Currency has not been confirmed. Amounts are shown in ledger units without conversion.';
        $this->assertSame(["'@Grant", '2026-02-01', '2026-02-28', "'+1100", "' =SUM(1,2)\n\"Bank\"", '60.06', '0.00', $review],
            fgetcsv($file, null, ',', '"', ''));
        $this->assertSame(["'@Grant", '2026-02-01', '2026-02-28', '4100', 'Income', '0.00', '60.06', $review],
            fgetcsv($file, null, ',', '"', ''));
        $this->assertFalse(fgetcsv($file, null, ',', '"', ''));
        fclose($file);
    }

    public function test_csv_requires_valid_dates_and_handles_empty_activity(): void
    {
        [$company, $headers] = $this->actingAsCompanyMember(['accounting' => ['read']]);
        $fund = $this->fund($company, 'Unused');
        $url = "/api/v1/fund-sources/{$fund->id}/activity";
        $csv = $url.'/accounts.csv';
        $this->withHeaders($headers)->getJson($csv)->assertUnprocessable()->assertJsonValidationErrors(['date_from', 'date_to']);
        $this->getJson($csv.'?date_from=2026-02-02&date_to=2026-02-01')->assertUnprocessable();
        $period = '?date_from=2026-02-01&date_to=2026-02-01';
        $this->getJson($csv.$period.'&line_account_id='.$fund->id)->assertUnprocessable()->assertJsonValidationErrors('line_account_id');
        $this->getJson($url.$period.'&line_account_id=bad&page=0&per_page=6')
            ->assertUnprocessable()->assertJsonValidationErrors(['line_account_id', 'page', 'per_page']);
        $this->getJson($url.$period)->assertOk()->assertJsonPath('accounts', [])->assertJsonPath('totals.debit', 0);
        $this->assertSame(1, substr_count($this->getJson($csv.$period)->assertOk()->streamedContent(), "\r\n"));
    }

    public function test_activity_sums_posted_journal_lines_for_the_fund_only(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        $general = $this->fund($company, 'General Fund');
        $trust = $this->fund($company, 'Trust Fund');
        $cash = $this->account($company, '1100', 'Cash', 'debit');
        $revenue = $this->account($company, '4100', 'Revenue', 'credit');

        $this->entry($company, $general, '2026-01-10', 'posted', [
            [$cash, 'debit', 100],
            [$revenue, 'credit', 100],
        ]);
        $this->entry($company, $general, '2026-01-11', 'draft', [
            [$cash, 'debit', 50],
            [$revenue, 'credit', 50],
        ]);
        $this->entry($company, $general, '2026-01-12', 'void', [
            [$cash, 'debit', 25],
            [$revenue, 'credit', 25],
        ]);
        $this->entry($company, $trust, '2026-01-13', 'posted', [
            [$cash, 'debit', 70],
            [$revenue, 'credit', 70],
        ]);

        $this->withHeaders($headers)
            ->getJson("/api/v1/fund-sources/{$general->getKey()}/activity")
            ->assertOk()
            ->assertJsonPath('fundSource.id', (string) $general->getKey())
            ->assertJsonPath('fundSource.archived', false)
            ->assertJsonPath('basis', 'posted_journal_activity')
            ->assertJsonPath('totals.debit', 100)
            ->assertJsonPath('totals.credit', 100)
            ->assertJsonPath('totals.netActivity', 0)
            ->assertJsonPath('totals.entryCount', 1)
            ->assertJsonPath('totals.lineCount', 2)
            ->assertJsonPath('lines.meta.total', 2)
            ->assertJsonPath('unassigned.entryCount', 0);

        $this->assertStringContainsString(
            'not available cash',
            (string) $this->withHeaders($headers)
                ->getJson("/api/v1/fund-sources/{$general->getKey()}/activity")
                ->json('notice')
        );
    }

    public function test_activity_date_filters_are_inclusive_and_optional(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        $fund = $this->fund($company, 'General Fund');
        $cash = $this->account($company, '1100', 'Cash', 'debit');
        $revenue = $this->account($company, '4100', 'Revenue', 'credit');

        foreach ([['2026-01-05', 10], ['2026-02-10', 20], ['2026-03-15', 30]] as [$date, $amount]) {
            $this->entry($company, $fund, $date, 'posted', [
                [$cash, 'debit', $amount],
                [$revenue, 'credit', $amount],
            ]);
        }

        $url = "/api/v1/fund-sources/{$fund->getKey()}/activity";

        $this->withHeaders($headers)->getJson($url)->assertOk()->assertJsonPath('totals.debit', 60);

        $this->withHeaders($headers)->getJson($url.'?date_from=2026-02-01')
            ->assertOk()->assertJsonPath('totals.debit', 50);

        $this->withHeaders($headers)->getJson($url.'?date_to=2026-02-28')
            ->assertOk()->assertJsonPath('totals.debit', 30);

        $this->withHeaders($headers)->getJson($url.'?date_from=2026-02-01&date_to=2026-02-28')
            ->assertOk()
            ->assertJsonPath('totals.debit', 20)
            ->assertJsonPath('period.from', '2026-02-01')
            ->assertJsonPath('period.to', '2026-02-28');

        $this->withHeaders($headers)->getJson($url.'?date_from=2026-03-01&date_to=2026-02-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date_to');
    }

    public function test_activity_lines_are_paginated_while_totals_cover_the_whole_period(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        $fund = $this->fund($company, 'General Fund');
        $cash = $this->account($company, '1100', 'Cash', 'debit');
        $revenue = $this->account($company, '4100', 'Revenue', 'credit');

        for ($i = 0; $i < 3; $i++) {
            $this->entry($company, $fund, '2026-01-'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT), 'posted', [
                [$cash, 'debit', 10],
                [$revenue, 'credit', 10],
            ]);
        }

        $url = "/api/v1/fund-sources/{$fund->getKey()}/activity?per_page=5";

        $first = $this->withHeaders($headers)->getJson($url)->assertOk()
            ->assertJsonPath('totals.lineCount', 6)
            ->assertJsonPath('lines.meta.total', 6)
            ->assertJsonPath('lines.meta.last_page', 2)
            ->assertJsonPath('lines.meta.per_page', 5);

        $this->assertCount(5, $first->json('lines.data'));

        $second = $this->withHeaders($headers)->getJson($url.'&page=2')->assertOk()
            ->assertJsonPath('lines.meta.current_page', 2);

        $this->assertCount(1, $second->json('lines.data'));
    }

    public function test_activity_for_an_archived_fund_source_remains_readable(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        $fund = $this->fund($company, 'Legacy Fund');
        $cash = $this->account($company, '1100', 'Cash', 'debit');
        $revenue = $this->account($company, '4100', 'Revenue', 'credit');

        $this->entry($company, $fund, '2026-01-10', 'posted', [
            [$cash, 'debit', 40],
            [$revenue, 'credit', 40],
        ]);

        $fund->delete();

        $this->withHeaders($headers)
            ->getJson("/api/v1/fund-sources/{$fund->getKey()}/activity")
            ->assertOk()
            ->assertJsonPath('fundSource.archived', true)
            ->assertJsonPath('totals.entryCount', 1)
            ->assertJsonPath('totals.debit', 40);
    }

    public function test_activity_rejects_a_fund_source_from_another_company(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        $otherCompany = Company::create([
            'name' => 'Other Activity Company '.$company->getKey(),
            'slug' => 'other-activity-company-'.$company->getKey(),
            'status' => 'active',
            'timezone' => 'UTC',
            'owner_user_id' => $company->owner_user_id,
        ]);

        $otherFund = FundSource::query()->create([
            'company_id' => $otherCompany->getKey(),
            'name' => 'Other Fund',
            'status' => 'active',
        ]);

        $this->withHeaders($headers)
            ->getJson("/api/v1/fund-sources/{$otherFund->getKey()}/activity")
            ->assertForbidden();
        $period = '/activity/accounts.csv?date_from=2026-01-01&date_to=2026-01-31';
        $this->getJson("/api/v1/fund-sources/{$otherFund->id}".$period)->assertForbidden();

        $local = $this->fund($company, 'Local');
        $foreign = $this->account($otherCompany, '1199', 'Private account', 'debit');
        $other = $this->account($otherCompany, '2199', 'Private liability', 'credit');
        // A foreign company's entry cannot affect this fund. An entry assigned
        // to this company with no local counterpart must withhold the report.
        $lines = [[$foreign, 'debit', 95], [$other, 'credit', 95]];
        $this->entry($otherCompany, $local, '2026-01-10', 'posted', $lines);
        $this->withHeaders($headers)->getJson("/api/v1/fund-sources/{$local->id}/activity")
            ->assertOk()->assertJsonPath('totals.lineCount', 0)->assertJsonCount(0, 'lines.data');
        $this->assertSame(1, substr_count($this->getJson("/api/v1/fund-sources/{$local->id}".$period)
            ->assertOk()->streamedContent(), "\r\n"));
        $this->entry($company, $local, '2026-01-10', 'posted', $lines);
        $this->withHeaders($headers)->getJson('/api/v1/fund-sources')
            ->assertOk()->assertJsonPath('data.0.usageCount', 1);
        foreach (['/activity', $period] as $suffix) {
            $this->getJson("/api/v1/fund-sources/{$local->id}".$suffix)->assertConflict()
                ->assertJsonPath('code', 'financial_report_amount_review')->assertHeaderMissing('Content-Disposition')
                ->assertDontSee($foreign->id)->assertDontSee($foreign->name);
        }
    }

    public function test_activity_requires_authentication(): void
    {
        $user = User::factory()->create();
        $company = Company::create([
            'name' => 'Unauthenticated Activity Company '.$user->id,
            'slug' => 'unauthenticated-activity-company-'.$user->id,
            'status' => 'active',
            'timezone' => 'UTC',
            'owner_user_id' => $user->getKey(),
        ]);
        $fund = $this->fund($company, 'General Fund');

        $this->getJson("/api/v1/fund-sources/{$fund->getKey()}/activity")
            ->assertUnauthorized();
        $this->getJson("/api/v1/fund-sources/{$fund->id}/activity/accounts.csv")->assertUnauthorized();
    }

    public function test_activity_requires_a_read_ability_but_accepts_journal_read(): void
    {
        [$companyWithoutAbility, $headersWithoutAbility] = $this->actingAsCompanyMember();
        $fundWithoutAbility = $this->fund($companyWithoutAbility, 'No Ability Fund');

        $this->withHeaders($headersWithoutAbility)
            ->getJson("/api/v1/fund-sources/{$fundWithoutAbility->getKey()}/activity")
            ->assertForbidden();
        $path = '/activity/accounts.csv?date_from=2026-01-01&date_to=2026-01-31';
        $this->getJson("/api/v1/fund-sources/{$fundWithoutAbility->id}".$path)->assertForbidden();

        [$companyWithJournalRead, $headersWithJournalRead] = $this->actingAsCompanyMember(['journal' => ['read']]);
        $fundWithJournalRead = $this->fund($companyWithJournalRead, 'Journal Read Fund');

        $this->withHeaders($headersWithJournalRead)
            ->getJson("/api/v1/fund-sources/{$fundWithJournalRead->getKey()}/activity")
            ->assertOk();
        $this->getJson("/api/v1/fund-sources/{$fundWithJournalRead->id}".$path)->assertOk();
    }

    private function fund(Company $company, string $name): FundSource
    {
        return FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => $name,
            'status' => 'active',
        ]);
    }

    private function account(Company $company, string $code, string $name, string $normalBalance): Account
    {
        return Account::factory()->create([
            'company_id' => $company->getKey(),
            'tenant_id' => $company->getKey(),
            'code' => $code,
            'name' => $name,
            'normal_balance' => $normalBalance,
            'type' => $normalBalance === 'debit' ? 'asset' : 'revenue',
            'is_posting' => true,
            'status' => 'active',
        ]);
    }

    /**
     * @param array<int, array{0: Account, 1: string, 2: float|int}> $lines
     */
    private function entry(Company $company, FundSource $fund, string $date, string $status, array $lines): JournalEntry
    {
        $this->entryNumber++;

        $entry = JournalEntry::query()->create([
            'company_id' => $company->getKey(),
            'entry_date' => $date,
            'prefix' => 'JE',
            'entry_number' => $this->entryNumber,
            'fund_source_id' => $fund->getKey(),
            'type' => 'general',
            'status' => $status,
            'amount' => array_reduce($lines, static fn ($total, $line) => $line[1] === 'debit'
                ? bcadd($total, (string) $line[2], 2) : $total, '0.00'),
        ]);

        foreach ($lines as [$account, $type, $amount]) {
            JournalItem::query()->create([
                'journal_entry_id' => $entry->getKey(),
                'account_id' => $account->getKey(),
                'description' => 'Activity line',
                'type' => $type,
                'amount' => $amount,
            ]);
        }

        return $entry;
    }

    /**
     * @return array{0: Company, 1: array<string, string>}
     */
    private function actingAsCompanyOwner(): array
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user, [], 'sanctum');

        $company = Company::create([
            'name' => 'Fund Activity Company '.$user->id,
            'slug' => 'fund-activity-company-'.$user->id,
            'status' => 'active',
            'timezone' => 'UTC',
            'owner_user_id' => $user->getKey(),
        ]);

        $user->forceFill(['company_id' => $company->getKey()])->save();

        return [$company, ['X-Company-ID' => (string) $company->getKey()]];
    }

    /**
     * @param array<string, array<int, string>> $modulePermissions
     * @return array{0: Company, 1: array<string, string>}
     */
    private function actingAsCompanyMember(array $modulePermissions = []): array
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();

        $company = Company::create([
            'name' => 'Fund Activity Member Company '.$member->id,
            'slug' => 'fund-activity-member-company-'.$member->id,
            'status' => 'active',
            'timezone' => 'UTC',
            'owner_user_id' => $owner->getKey(),
        ]);

        $member->forceFill(['company_id' => $company->getKey()])->save();

        $membership = TenantMembership::create([
            'tenant_id' => $company->getKey(),
            'user_id' => $member->getKey(),
            'status' => 'active',
            'invited_by_user_id' => $owner->getKey(),
            'joined_at' => now(),
        ]);

        if ($modulePermissions !== []) {
            $role = Role::create([
                'tenant_id' => $company->getKey(),
                'system_generated' => false,
                'key' => 'fund-activity-role-'.$member->id,
                'name' => 'Fund Activity Role',
                'department' => 'Finance',
                'status' => 'active',
                'access_level' => 'read',
                'permission_scope' => 'department',
                'module_permissions' => $modulePermissions,
                'description' => 'Role used by the fund activity contract test.',
            ]);

            $membership->roles()->attach($role->id);
        }

        Sanctum::actingAs($member, [], 'sanctum');

        return [$company, ['X-Company-ID' => (string) $company->getKey()]];
    }
}
