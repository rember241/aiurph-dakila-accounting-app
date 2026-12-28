<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Users\Models\Company;
use Tests\TestCase;

final class ReportComparisonTest extends TestCase
{
    use RefreshDatabase;

    private array $income;

    private array $balance;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        Sanctum::actingAs($user, [], 'sanctum');
        $company = Company::query()->create([
            'name' => 'Reports', 'slug' => 'reports', 'status' => 'active', 'timezone' => 'UTC', 'owner_user_id' => $user->id,
        ]);
        $user->forceFill(['company_id' => $company->id])->save();
        $this->withHeaders(['X-Company-ID' => $company->id]);
        $ids = [];
        foreach (['asset', 'liability', 'equity', 'revenue', 'expense'] as $type) {
            $ids[$type] = Account::query()->create([
                'company_id' => $company->id, 'type' => $type, 'code' => $type, 'name' => $type,
                'is_posting' => true, 'status' => 'active',
            ])->id;
        }
        $this->income = ['accountIds' => [$ids['revenue'], $ids['expense']]];
        $this->balance = ['accountIds' => [$ids['asset'], $ids['liability'], $ids['equity']]];
    }

    public function test_cash_flow_uses_whole_month_windows_or_inclusive_calendar_days(): void
    {
        foreach ([
            ['2026-01-01', '2026-12-31', '2025-01-01', '2025-12-31'],
            ['2026-04-01', '2026-06-30', '2026-01-01', '2026-03-31'],
            ['2025-07-01', '2026-06-30', '2024-07-01', '2025-06-30'],
            ['2025-01-01', '2026-12-31', '2023-01-01', '2024-12-31'],
            ['2024-03-01', '2024-03-31', '2024-02-01', '2024-02-29'],
            ['2024-03-02', '2024-03-05', '2024-02-27', '2024-03-01'],
            ['2024-03-01', '2024-03-01', '2024-02-29', '2024-02-29'],
        ] as [$startDate, $endDate, $from, $to]) {
            $this->getJson('/api/v1/cash-flow?'.http_build_query(compact('startDate', 'endDate') + [
                'compareEnabled' => 'true', 'comparisonMode' => 'previous_period',
            ]))->assertOk()->assertJsonPath('comparisonPeriod.startDate', $from)
                ->assertJsonPath('comparisonPeriod.endDate', $to);
        }
    }

    public function test_income_chains_keep_the_original_window_and_label_precision(): void
    {
        foreach ([
            ['2026-01-01', '2026-12-31', ['2026', '2025', '2024']],
            ['2026-04-01', '2026-06-30', ['Apr 1, 2026 - Jun 30, 2026', 'Jan 1, 2026 - Mar 31, 2026', 'Oct 1, 2025 - Dec 31, 2025']],
            ['2025-07-01', '2026-06-30', ['Jul 1, 2025 - Jun 30, 2026', 'Jul 1, 2024 - Jun 30, 2025', 'Jul 1, 2023 - Jun 30, 2024']],
            ['2025-01-01', '2026-12-31', ['Jan 1, 2025 - Dec 31, 2026', 'Jan 1, 2023 - Dec 31, 2024', 'Jan 1, 2021 - Dec 31, 2022']],
            ['2025-03-01', '2025-03-28', ['Mar 1, 2025 - Mar 28, 2025', 'February 2025', 'Jan 4, 2025 - Jan 31, 2025']],
        ] as [$startDate, $endDate, $labels]) {
            $this->getJson('/api/v1/income-statement?'.http_build_query($this->income + compact('startDate', 'endDate') + [
                'compareWith' => 'period', 'numberOfPeriods' => 2,
            ]))->assertOk()->assertJsonPath('labels', $labels);
        }
    }

    public function test_year_comparisons_preserve_february_ends_without_overflow(): void
    {
        foreach (['2024-02-29' => '2023-02-28', '2025-02-28' => '2024-02-29'] as $date => $prior) {
            $range = ['startDate' => substr($date, 0, 8).'01', 'endDate' => $date];
            $this->getJson('/api/v1/cash-flow?'.http_build_query($range + [
                'compareEnabled' => '1', 'comparisonMode' => 'previous_year',
            ]))->assertOk()->assertJsonPath('comparisonPeriod.endDate', $prior);
            $this->getJson('/api/v1/income-statement?'.http_build_query($this->income + $range + [
                'compareWith' => 'fiscalYear',
            ]))->assertOk()->assertJsonPath('labels', ['February '.substr($date, 0, 4), 'February '.substr($prior, 0, 4), 'Variance']);
            $this->getJson('/api/v1/balance-sheet?'.http_build_query($this->balance + [
                'date' => $date, 'compareWith' => 'fiscalYear',
            ]))->assertOk()->assertJsonPath('labels.1', 'February '.substr($prior, -2).', '.substr($prior, 0, 4));
        }
    }

    public function test_custom_dates_are_required_on_generation_and_supported_downloads(): void
    {
        $range = ['startDate' => '2026-01-01', 'endDate' => '2026-12-31'];
        foreach (['', '/download'] as $suffix) {
            $specific = ['compareWith' => 'specific', 'fileType' => 'csv'];
            $this->getJson('/api/v1/balance-sheet'.$suffix.'?'.http_build_query($this->balance + $specific + ['date' => $range['endDate']]))
                ->assertUnprocessable()->assertJsonValidationErrors('compareDate');
            $this->assertRequiredRange('income-statement'.$suffix, $this->income + $range + $specific, 'compare');
        }
        $this->assertRequiredRange('cash-flow', $range + ['compareEnabled' => 'true', 'comparisonMode' => 'custom'], 'comparison');
    }

    private function assertRequiredRange(string $route, array $query, string $prefix): void
    {
        $start = $prefix.'StartDate';
        $end = $prefix.'EndDate';
        foreach ([[], [$start => '2025-01-01'], [$end => '2025-12-31']] as $provided) {
            $this->getJson('/api/v1/'.$route.'?'.http_build_query($query + $provided))
                ->assertUnprocessable()->assertJsonValidationErrors(array_diff([$start, $end], array_keys($provided)));
        }
    }
}
