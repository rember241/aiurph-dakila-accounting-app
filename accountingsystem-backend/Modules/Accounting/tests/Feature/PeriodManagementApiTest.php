<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Database\Seeders\FiscalYearPeriodSeeder;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\PeriodManagement\AccountingPeriod;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Accounting\Services\PeriodManagement\PostingPeriodGuard;
use Modules\Users\Models\Tenant;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PeriodManagementApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->actingAsCompanyUser(['period.read', 'period.write']);
    }

    public static function calendarDamage(): array
    {
        return [
            'invalid year start' => ['fiscal_years', 'start_date', 'not-a-day', '-infinity'],
            'invalid year end' => ['fiscal_years', 'end_date', '2026-12-31 12:00:00', '10000-01-01'],
            'invalid period start' => ['accounting_periods', 'start_date', '2026-02-30', '-infinity'],
            'invalid period end' => ['accounting_periods', 'end_date', '2026-03-31 00:00:01', 'infinity'],
            'reversed year' => ['fiscal_years', 'start_date', '2027-01-01'],
            'reversed period' => ['accounting_periods', 'end_date', '2026-02-28'],
            'period escapes year' => ['fiscal_years', 'end_date', '2026-03-30'],
            'one day period overlap' => ['period_overlap'],
            'overlapping fiscal years' => ['year_overlap'],
        ];
    }

    #[DataProvider('calendarDamage')]
    public function test_damaged_calendar_never_grants_posting_activation_or_transition(
        string $table, string $field = '', string $value = '', ?string $postgres = null,
    ): void {
        $year = $this->createFiscalYear(['code' => 'FY26', 'name' => 'Current', 'is_current' => true,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $period = $year->periods()->create(['period_number' => 3, 'name' => 'March', 'status' => 'open',
            'start_date' => '2026-03-01', 'end_date' => '2026-03-31']);
        if ($table === 'period_overlap') {
            $year->periods()->create(['period_number' => 4, 'name' => 'April', 'status' => 'closed',
                'start_date' => '2026-03-31', 'end_date' => '2026-04-30']);
        } elseif ($table === 'year_overlap') {
            $this->createFiscalYear(['code' => 'FY27', 'name' => 'Next', 'is_current' => false,
                'start_date' => '2026-03-31', 'end_date' => '2027-03-30']);
        } else {
            DB::table($table)->where('id', $table === 'fiscal_years' ? $year->id : $period->id)
                ->update([$field => DB::getDriverName() === 'pgsql' ? ($postgres ?? $value) : $value]);
        }

        try {
            app(PostingPeriodGuard::class)->lock($this->company->id, '2026-03-15');
            $this->fail('Invalid calendar allowed posting.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('date', $error->errors());
        }
        $url = '/api/v1/accounting/period-management';
        $this->postJson("$url/fiscal-years/{$year->id}/set-current")->assertUnprocessable()->assertJsonValidationErrors('fiscal_year_id');
        foreach (['soft_closed', 'closed'] as $status) {
            $this->patchJson("$url/periods/{$period->id}/status", ['status' => $status, 'reason' => 'Period checked'])
                ->assertUnprocessable()->assertJsonValidationErrors('status');
        }
        $this->assertDatabaseHas('accounting_periods', ['id' => $period->id, 'status' => 'open']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'fiscal_year.set_current']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'accounting_period.status_transitioned']);
    }

    public function test_midnight_bounds_and_another_company_do_not_invalidate_a_local_historical_period(): void
    {
        $company = $this->company->id;
        $other = $this->actingAsCompanyUser(['period.read', 'period.write']);
        foreach ([$company, $other->id] as $id) {
            $year = FiscalYear::create(['company_id' => $id, 'code' => 'FY26', 'name' => 'Historical', 'is_current' => false,
                'status' => 'open', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
            $year->periods()->create(['period_number' => 1, 'name' => 'January', 'status' => 'open',
                'start_date' => '2026-01-01', 'end_date' => '2026-01-31']);
        }
        DB::table('accounting_periods')->where('company_id', $company)->update(['end_date' => '2026-01-31 00:00:00']);
        DB::table('fiscal_years')->where('company_id', $company)->update(['start_date' => '2026-01-01 00:00:00']);
        $period = app(PostingPeriodGuard::class)->lock($company, '2026-01-31 00:00:00');
        $this->assertSame('2026-01-31', $period->end_date->toDateString());
        $this->assertSame($company, $period->company_id);
        $this->expectException(ValidationException::class);
        app(PostingPeriodGuard::class)->lock($company, '2026-01-15 12:00:00');
    }

    public function test_bad_active_year_cannot_be_cast_for_reads_or_implicitly_closed_by_rollover(): void
    {
        $url = '/api/v1/accounting/period-management';
        foreach ([2026, 2027] as $year) {
            $ids[$year] = $this->postJson("$url/fiscal-years", [
                'code' => "FY{$year}", 'name' => "Fiscal year {$year}", 'is_current' => $year === 2026,
                'start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31",
            ])->assertCreated()->json('id');
        }
        DB::table('fiscal_years')->where('id', $ids[2026])
            ->update(['end_date' => DB::getDriverName() === 'pgsql' ? 'infinity' : 'not-a-date']);
        foreach (['fiscal-years', 'fiscal-years/current', 'kpi', 'periods?isPaginated=false', 'periods?fiscal_year_id='.$ids[2026]] as $path) {
            $this->getJson("$url/$path")->assertUnprocessable();
        }
        $this->postJson("$url/fiscal-years/{$ids[2027]}/set-current")->assertUnprocessable();
        $this->assertDatabaseHas('fiscal_years', ['id' => $ids[2026], 'is_current' => true]);
        $this->assertSame(24, AccountingPeriod::where('status', 'open')->count());
    }

    public function test_can_create_fiscal_year_and_generate_periods(): void
    {
        $payload = [
            'code' => 'FY2026',
            'name' => 'Fiscal Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => true,
        ];

        $res = $this->postJson('/api/v1/accounting/period-management/fiscal-years', $payload);

        $res->assertStatus(201)
            ->assertJsonPath('code', 'FY2026')
            ->assertJsonPath('is_current', true)
            ->assertJsonPath('status', 'open')
            ->assertJsonCount(12, 'periods');

        $this->assertDatabaseHas('fiscal_years', [
            'code' => 'FY2026',
            'name' => 'Fiscal Year 2026',
            'is_current' => true,
            'status' => 'open',
        ]);

        $this->assertDatabaseCount('accounting_periods', 12);
        $this->assertDatabaseCount('fiscal_years', 1);
    }

    public function test_non_current_fiscal_year_is_created_as_closed(): void
    {
        $payload = [
            'code' => 'FY2025',
            'name' => 'Fiscal Year 2025',
            'start_date' => '2025-01-01',
            'end_date' => '2025-12-31',
            'is_current' => false,
        ];

        $res = $this->postJson('/api/v1/accounting/period-management/fiscal-years', $payload);

        $res->assertStatus(201)
            ->assertJsonPath('code', 'FY2025')
            ->assertJsonPath('is_current', false)
            ->assertJsonPath('status', 'closed');

        $this->assertDatabaseHas('fiscal_years', [
            'code' => 'FY2025',
            'is_current' => false,
            'status' => 'closed',
        ]);

        $this->assertSame(
            12,
            AccountingPeriod::query()
                ->where('fiscal_year_id', (string)$res->json('id'))
                ->where('status', 'open')
                ->count()
        );
    }

    public function test_activating_a_year_preserves_prepared_years_and_never_reopens_final_periods(): void
    {
        $url = '/api/v1/accounting/period-management/fiscal-years';
        foreach ([2027, 2028] as $year) {
            $ids[$year] = $this->postJson($url, [
                'code' => "FY{$year}", 'name' => "Fiscal year {$year}", 'is_current' => false,
                'start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31",
            ])->assertCreated()->json('id');
        }

        $this->postJson("{$url}/{$ids[2027]}/set-current")->assertOk();
        $this->assertSame(12, AccountingPeriod::where('fiscal_year_id', $ids[2028])->where('status', 'open')->count());
        $this->postJson("{$url}/{$ids[2028]}/set-current", ['reason' => 'Annual rollover'])->assertOk();
        $this->assertSame(12, AccountingPeriod::where('fiscal_year_id', $ids[2027])->where('status', 'closed')->count());
        $this->assertSame(12, AccountingPeriod::where('fiscal_year_id', $ids[2028])->where('status', 'open')->count());
        $audit = AuditLog::where('action', 'fiscal_year.set_current')->where('auditable_id', $ids[2028])->sole();
        $this->assertSame('Annual rollover', $audit->meta['reason']);
        $this->assertCount(12, $audit->meta['periods_closed']);
        $closedAt = FiscalYear::findOrFail($ids[2027])->closed_at;
        $this->postJson("{$url}/{$ids[2027]}/set-current")->assertUnprocessable()->assertJsonValidationErrors('fiscal_year_id');
        $this->patchJson("{$url}/{$ids[2027]}", ['code' => 'FY2027', 'name' => '2027', 'status' => 'open'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertTrue($closedAt->equalTo(FiscalYear::findOrFail($ids[2027])->closed_at));
        $this->assertDatabaseHas('fiscal_years', ['id' => $ids[2028], 'is_current' => true, 'status' => 'open']);
        $this->assertSame(12, AccountingPeriod::where('fiscal_year_id', $ids[2028])->where('status', 'open')->count());
    }

    public function test_can_set_current_fiscal_year(): void
    {
        $oldCurrent = $this->createFiscalYear([
            'code' => 'FY2025',
            'name' => 'Fiscal Year 2025',
            'start_date' => '2025-01-01',
            'end_date' => '2025-12-31',
            'is_current' => true,
        ]);

        $target = $this->createFiscalYear([
            'code' => 'FY2026',
            'name' => 'Fiscal Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => false,
        ]);

        $oldCurrentPeriod = AccountingPeriod::query()->create([
            'fiscal_year_id' => $oldCurrent->id,
            'period_number' => 1,
            'name' => 'Jan 2025',
            'start_date' => '2025-01-01',
            'end_date' => '2025-01-31',
            'status' => 'open',
            'lock_ap' => false,
            'lock_ar' => false,
            'lock_inventory' => false,
        ]);

        $target->periods()->create([
            'period_number' => 1, 'name' => 'Jan 2026', 'start_date' => '2026-01-01',
            'end_date' => '2026-01-31', 'status' => 'open',
        ]);
        $res = $this->postJson("/api/v1/accounting/period-management/fiscal-years/{$target->id}/set-current");

        $res->assertOk()
            ->assertJsonPath('id', $target->id)
            ->assertJsonPath('is_current', true)
            ->assertJsonPath('status', 'open');

        $oldCurrent->refresh();
        $target->refresh();
        $oldCurrentPeriod->refresh();

        $this->assertFalse($oldCurrent->is_current);
        $this->assertSame('closed', $oldCurrent->status->value);
        $this->assertTrue($target->is_current);
        $this->assertSame('open', $target->status->value);
        $this->assertSame('closed', $oldCurrentPeriod->status->value);
        $this->assertTrue($oldCurrentPeriod->lock_ap);
        $this->assertTrue($oldCurrentPeriod->lock_ar);
        $this->assertTrue($oldCurrentPeriod->lock_inventory);
        $this->assertNotNull($oldCurrentPeriod->closed_at);
        $audit = AuditLog::where('action', 'fiscal_year.set_current')->sole();
        $this->assertSame($oldCurrent->id, $audit->meta['years_closed'][0]['id']);
        $this->assertSame($oldCurrentPeriod->id, $audit->meta['periods_closed'][0]['id']);
        $this->assertDatabaseCount('fiscal_years', 2);
        $this->assertSame(
            1,
            FiscalYear::query()->where('is_current', true)->count()
        );
        $this->assertSame(
            1,
            FiscalYear::query()->where('status', 'open')->count()
        );
    }

    public function test_cannot_delete_a_year_with_a_journal_even_after_voiding(): void
    {
        $year = $this->postJson('/api/v1/accounting/period-management/fiscal-years', [
            'code' => 'FY2033', 'name' => 'Fiscal Year 2033', 'start_date' => '2033-01-01',
            'end_date' => '2033-12-31', 'is_current' => false,
        ])->assertCreated()->json('id');
        $fund = FundSource::create(['company_id' => $this->company->id, 'name' => 'Test', 'status' => 'active']);
        JournalEntry::create([
            'company_id' => $this->company->id, 'fund_source_id' => $fund->id, 'prefix' => 'GJ',
            'entry_number' => 1, 'entry_date' => '2033-12-31', 'type' => 'general', 'amount' => 100, 'status' => 'void',
        ]);
        $this->deleteJson("/api/v1/accounting/period-management/fiscal-years/{$year}")
            ->assertUnprocessable()->assertJsonValidationErrors('fiscal_year_id');
        DB::table('journal_entries')->where('company_id', $this->company->id)
            ->update(['entry_date' => DB::getDriverName() === 'pgsql' ? '-infinity' : '2033-13-31']);
        $this->deleteJson("/api/v1/accounting/period-management/fiscal-years/{$year}")
            ->assertUnprocessable()->assertJsonValidationErrors('fiscal_year_id');
        $this->assertDatabaseHas('fiscal_years', ['id' => $year]);
        $this->assertDatabaseCount('accounting_periods', 12);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'fiscal_year.deleted']);
    }

    public function test_can_delete_fiscal_year_and_cascade_periods(): void
    {
        $payload = [
            'code' => 'FY2033',
            'name' => 'Fiscal Year 2033',
            'start_date' => '2033-01-01',
            'end_date' => '2033-12-31',
            'is_current' => false,
        ];

        $create = $this->postJson('/api/v1/accounting/period-management/fiscal-years', $payload);
        $create->assertStatus(201);

        $fiscalYearId = (string)$create->json('id');

        $this->assertDatabaseHas('fiscal_years', ['id' => $fiscalYearId]);
        $this->assertSame(12, AccountingPeriod::query()->where('fiscal_year_id', $fiscalYearId)->count());

        $delete = $this->deleteJson("/api/v1/accounting/period-management/fiscal-years/{$fiscalYearId}");
        $delete->assertOk()->assertJsonPath('message', 'Fiscal year deleted successfully');

        $this->assertDatabaseMissing('fiscal_years', ['id' => $fiscalYearId]);
        $this->assertSame(0, AccountingPeriod::query()->where('fiscal_year_id', $fiscalYearId)->count());
    }

    public function test_archived_activity_without_a_journal_protects_its_year_and_undatable_rows_require_review(): void
    {
        $path = '/api/v1/accounting/period-management/fiscal-years';
        $year = $this->postJson($path, [
            'code' => 'FY2033', 'name' => 'Fiscal Year 2033', 'start_date' => '2033-01-01',
            'end_date' => '2033-12-31', 'is_current' => false,
        ])->assertCreated()->json('id');
        Schema::create('sales_invoices', function (Blueprint $table) {
            $table->uuid('company_id');
            $table->date('invoice_date')->nullable();
        });
        DB::table('sales_invoices')->insert([
            ['company_id' => (string) Str::uuid(), 'invoice_date' => '2033-12-31'],
            ['company_id' => $this->company->id, 'invoice_date' => '2033-01-01'],
        ]);
        $local = DB::table('sales_invoices')->where('company_id', $this->company->id);
        foreach (['2033-01-01', null] as $date) {
            $local->update(['invoice_date' => $date]);
            $this->deleteJson("$path/$year")->assertUnprocessable()->assertJsonValidationErrors('fiscal_year_id');
            $this->assertDatabaseHas('fiscal_years', ['id' => $year]);
            $this->assertDatabaseCount('accounting_periods', 12);
            $this->assertDatabaseMissing('audit_logs', ['action' => 'fiscal_year.deleted']);
        }
        $local->update(['invoice_date' => '2034-01-01']);
        $this->deleteJson("$path/$year")->assertOk();
        $this->assertDatabaseCount('sales_invoices', 2);
    }

    public function test_can_update_fiscal_year_code_and_name_without_changing_status(): void
    {
        $fiscalYear = $this->createFiscalYear([
            'code' => 'FY2028',
            'name' => 'Fiscal Year 2028',
            'start_date' => '2028-01-01',
            'end_date' => '2028-12-31',
            'is_current' => true,
            'status' => 'open',
        ]);

        AccountingPeriod::query()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'period_number' => 1,
            'name' => 'Jan 2028',
            'start_date' => '2028-01-01',
            'end_date' => '2028-01-31',
            'status' => 'open',
            'lock_ap' => false,
            'lock_ar' => false,
            'lock_inventory' => false,
        ]);

        $res = $this->patchJson("/api/v1/accounting/period-management/fiscal-years/{$fiscalYear->id}", [
            'code' => 'FY2028-REV',
            'name' => 'FY 2028 Revised',
            'status' => 'open',
        ]);

        $res->assertOk()
            ->assertJsonPath('data.code', 'FY2028-REV')
            ->assertJsonPath('data.name', 'FY 2028 Revised')
            ->assertJsonPath('data.status', 'open');

        $this->assertDatabaseHas('fiscal_years', [
            'id' => $fiscalYear->id,
            'code' => 'FY2028-REV',
            'name' => 'FY 2028 Revised',
            'status' => 'open',
        ]);
    }

    public function test_cannot_change_fiscal_year_status_when_any_period_is_not_closed(): void
    {
        $fiscalYear = $this->createFiscalYear([
            'code' => 'FY2029',
            'name' => 'Fiscal Year 2029',
            'start_date' => '2029-01-01',
            'end_date' => '2029-12-31',
            'is_current' => true,
            'status' => 'open',
        ]);

        AccountingPeriod::query()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'period_number' => 1,
            'name' => 'Jan 2029',
            'start_date' => '2029-01-01',
            'end_date' => '2029-01-31',
            'status' => 'open',
            'lock_ap' => false,
            'lock_ar' => false,
            'lock_inventory' => false,
        ]);

        $res = $this->patchJson("/api/v1/accounting/period-management/fiscal-years/{$fiscalYear->id}", [
            'code' => 'FY2029',
            'name' => 'Fiscal Year 2029',
            'status' => 'closed',
        ]);

        $res->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $fiscalYear->refresh();
        $this->assertSame('open', $fiscalYear->status->value);
        $this->assertTrue($fiscalYear->is_current);
    }

    public function test_can_change_fiscal_year_status_when_all_periods_are_closed(): void
    {
        $fiscalYear = $this->createFiscalYear([
            'code' => 'FY2030',
            'name' => 'Fiscal Year 2030',
            'start_date' => '2030-01-01',
            'end_date' => '2030-12-31',
            'is_current' => true,
            'status' => 'open',
        ]);

        AccountingPeriod::query()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'period_number' => 1,
            'name' => 'Jan 2030',
            'start_date' => '2030-01-01',
            'end_date' => '2030-01-31',
            'status' => 'closed',
            'lock_ap' => true,
            'lock_ar' => true,
            'lock_inventory' => true,
            'closed_at' => now(),
        ]);

        $res = $this->patchJson("/api/v1/accounting/period-management/fiscal-years/{$fiscalYear->id}", [
            'code' => 'FY2030',
            'name' => 'Fiscal Year 2030',
            'status' => 'closed',
        ]);

        $res->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.is_current', false);

        $fiscalYear->refresh();
        $this->assertSame('closed', $fiscalYear->status->value);
        $this->assertFalse($fiscalYear->is_current);
        $this->assertNotNull($fiscalYear->closed_at);
    }

    public function test_prepared_year_cannot_be_opened_by_edit_while_another_year_is_current(): void
    {
        $url = '/api/v1/accounting/period-management/fiscal-years';
        foreach ([2026, 2027] as $year) {
            $ids[$year] = $this->postJson($url, [
                'code' => "FY{$year}", 'name' => "Fiscal year {$year}", 'is_current' => $year === 2026,
                'start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31",
            ])->assertCreated()->json('id');
        }

        $this->patchJson("{$url}/{$ids[2027]}", [
            'code' => 'FY2027', 'name' => 'Bypass', 'status' => 'open', 'reason' => 'Early activation',
        ])->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('fiscal_years', ['id' => $ids[2026], 'status' => 'open', 'is_current' => true]);
        $this->assertDatabaseHas('fiscal_years', [
            'id' => $ids[2027], 'name' => 'Fiscal year 2027', 'status' => 'closed', 'is_current' => false,
        ]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'fiscal_year.updated']);
        $this->assertSame(24, AccountingPeriod::where('status', 'open')->count());
    }

    public function test_invalid_period_dates_block_activation_before_closing_the_current_year(): void
    {
        $url = '/api/v1/accounting/period-management/fiscal-years';
        foreach ([2026, 2027] as $year) {
            $ids[$year] = $this->postJson($url, [
                'code' => "FY{$year}", 'name' => "Fiscal year {$year}", 'is_current' => $year === 2026,
                'start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31",
            ])->assertCreated()->json('id');
        }

        AccountingPeriod::where('fiscal_year_id', $ids[2027])->where('period_number', 12)
            ->update(['end_date' => '2028-01-01']);
        $this->postJson("{$url}/{$ids[2027]}/set-current", ['reason' => 'Rollover'])
            ->assertUnprocessable()->assertJsonValidationErrors('fiscal_year_id');
        $this->assertDatabaseHas('fiscal_years', ['id' => $ids[2026], 'status' => 'open', 'is_current' => true]);
        $this->assertSame(24, AccountingPeriod::where('status', 'open')->count());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'fiscal_year.set_current']);
    }

    public function test_soft_closed_period_requires_current_year_to_reopen(): void
    {
        $year = $this->createFiscalYear([
            'code' => 'FY2027', 'name' => 'Legacy open year', 'is_current' => false, 'status' => 'open',
            'start_date' => '2027-01-01', 'end_date' => '2027-12-31',
        ]);
        $period = $year->periods()->create([
            'period_number' => 1, 'name' => 'Jan 2027', 'start_date' => '2027-01-01',
            'end_date' => '2027-01-31', 'status' => 'soft_closed', 'lock_ar' => true,
        ]);
        $url = "/api/v1/accounting/period-management/periods/{$period->id}/status";
        $payload = ['status' => 'open', 'reason' => 'Resume receivables'];
        $this->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertTrue($period->refresh()->lock_ar);
        $this->postJson("/api/v1/accounting/period-management/fiscal-years/{$year->id}/set-current", [
            'reason' => 'Activate calendar',
        ])->assertOk();
        $this->patchJson($url, $payload)->assertOk()->assertJsonPath('data.lock_ar', false);
        $audit = AuditLog::where('action', 'accounting_period.status_transitioned')->sole();
        $this->assertSame('Resume receivables', $audit->meta['reason']);
    }

    public function test_reopening_requires_set_current_even_without_an_active_year_and_preserves_period_states(): void
    {
        $fiscalYear = $this->createFiscalYear([
            'code' => 'FY2031',
            'name' => 'Fiscal Year 2031',
            'start_date' => '2031-01-01',
            'end_date' => '2031-12-31',
            'is_current' => false,
            'status' => 'closed',
        ]);

        $openPeriod = AccountingPeriod::query()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'period_number' => 1,
            'name' => 'Jan 2031',
            'start_date' => '2031-01-01',
            'end_date' => '2031-01-31',
            'status' => 'open',
            'lock_ap' => false,
            'lock_ar' => false,
            'lock_inventory' => false,
        ]);

        $closedPeriod = AccountingPeriod::query()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'period_number' => 2,
            'name' => 'Feb 2031',
            'start_date' => '2031-02-01',
            'end_date' => '2031-02-28',
            'status' => 'closed',
            'lock_ap' => true,
            'lock_ar' => true,
            'lock_inventory' => true,
            'closed_at' => now(),
        ]);

        $res = $this->patchJson("/api/v1/accounting/period-management/fiscal-years/{$fiscalYear->id}", [
            'code' => 'FY2031',
            'name' => 'Fiscal Year 2031 Reopened',
            'status' => 'open',
        ]);

        $res->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson("/api/v1/accounting/period-management/fiscal-years/{$fiscalYear->id}/set-current", [
            'reason' => 'Resume posting',
        ])->assertOk()->assertJsonPath('status', 'open')->assertJsonPath('is_current', true);
        $this->assertSame('Resume posting', AuditLog::where('action', 'fiscal_year.set_current')->sole()->meta['reason']);

        $fiscalYear->refresh();
        $openPeriod->refresh();
        $closedPeriod->refresh();

        $this->assertSame('open', $fiscalYear->status->value);
        $this->assertNull($fiscalYear->closed_at);

        $this->assertSame('open', $openPeriod->status->value);
        $this->assertFalse($openPeriod->lock_ap);
        $this->assertFalse($openPeriod->lock_ar);
        $this->assertFalse($openPeriod->lock_inventory);

        $this->assertSame('closed', $closedPeriod->status->value);
        $this->assertTrue($closedPeriod->lock_ap);
        $this->assertTrue($closedPeriod->lock_ar);
        $this->assertTrue($closedPeriod->lock_inventory);
    }

    public function test_closed_fiscal_year_blocks_posting_even_if_period_is_open(): void
    {
        $fiscalYear = $this->createFiscalYear([
            'code' => 'FY2032',
            'name' => 'Fiscal Year 2032',
            'start_date' => '2032-01-01',
            'end_date' => '2032-12-31',
            'is_current' => false,
            'status' => 'closed',
        ]);

        $period = AccountingPeriod::query()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'period_number' => 1,
            'name' => 'Jan 2032',
            'start_date' => '2032-01-01',
            'end_date' => '2032-01-31',
            'status' => 'open',
            'lock_ap' => false,
            'lock_ar' => false,
            'lock_inventory' => false,
        ]);

        $this->assertFalse($period->canAcceptPosting('ap'));
        $this->assertFalse($period->canAcceptPosting('ar'));
        $this->assertFalse($period->canAcceptPosting('inventory'));
        $this->assertFalse($period->canAcceptPosting('gl'));
    }

    public function test_fiscal_year_period_seeder_creates_exactly_20_fiscal_years(): void
    {
        if (!class_exists(FiscalYearPeriodSeeder::class)) {
            $this->markTestSkipped('FiscalYearPeriodSeeder class is not available in this branch.');
        }

        $legacyFiscalYear = $this->createFiscalYear([
            'code' => 'FY-LEGACY',
            'name' => 'Fiscal Year Legacy',
            'start_date' => '2000-01-01',
            'end_date' => '2000-12-31',
            'is_current' => false,
        ]);

        AccountingPeriod::query()->create([
            'fiscal_year_id' => $legacyFiscalYear->id,
            'period_number' => 1,
            'name' => 'Jan 2000',
            'start_date' => '2000-01-01',
            'end_date' => '2000-01-31',
            'status' => 'closed',
            'lock_ap' => true,
            'lock_ar' => true,
            'lock_inventory' => true,
            'closed_at' => now(),
        ]);

        $this->seed(FiscalYearPeriodSeeder::class);

        $this->assertDatabaseCount('fiscal_years', 20);
        $this->assertDatabaseCount('accounting_periods', 240);
        $this->assertDatabaseMissing('fiscal_years', ['code' => 'FY-LEGACY']);
        $this->assertSame(1, FiscalYear::query()->where('is_current', true)->count());
        $this->assertSame(1, FiscalYear::query()->where('status', 'open')->count());
    }

    public function test_can_list_fiscal_years_filtered_by_is_current(): void
    {
        $current = $this->createFiscalYear([
            'code' => 'FY2026',
            'name' => 'Fiscal Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => true,
        ]);

        $this->createFiscalYear([
            'code' => 'FY2025',
            'name' => 'Fiscal Year 2025',
            'start_date' => '2025-01-01',
            'end_date' => '2025-12-31',
            'is_current' => false,
        ]);

        $res = $this->getJson('/api/v1/accounting/period-management/fiscal-years?is_current=true&pageSize=10');

        $res->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $current->id);
    }

    public function test_can_list_fiscal_years_filtered_by_search(): void
    {
        $match = $this->createFiscalYear([
            'code' => 'FY2026',
            'name' => 'Fiscal Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => true,
        ]);

        $this->createFiscalYear([
            'code' => 'FY2025',
            'name' => 'Fiscal Year 2025',
            'start_date' => '2025-01-01',
            'end_date' => '2025-12-31',
            'is_current' => false,
        ]);

        $res = $this->getJson('/api/v1/accounting/period-management/fiscal-years?search=2026&pageSize=10');

        $res->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $match->id);
    }

    public function test_equal_and_opposite_earnings_in_distinct_funds_block_final_close_and_rollover(): void
    {
        $company = $this->company->id;
        $base = '/api/v1/accounting/period-management';
        $year = $this->createFiscalYear([
            'code' => 'FY26', 'name' => 'Current', 'is_current' => true,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
        ]);
        $period = $year->periods()->create(['period_number' => 12, 'name' => 'December', 'status' => 'soft_closed',
            'start_date' => '2026-12-01', 'end_date' => '2026-12-31']);
        $next = $this->postJson("$base/fiscal-years", [
            'code' => 'FY27', 'name' => 'Next year', 'is_current' => false,
            'start_date' => '2027-01-01', 'end_date' => '2027-12-31',
        ])->assertCreated()->json('id');
        foreach (['asset', 'equity', 'revenue', 'expense'] as $type) {
            $accounts[$type] = Account::factory()->create(['company_id' => $company, 'type' => $type, 'is_posting' => true]);
        }
        foreach (['A', 'B'] as $name) {
            $funds[$name] = FundSource::create(['company_id' => $company, 'name' => $name, 'status' => 'active']);
        }
        $post = function ($number, $fund, $debit, $credit, $type = 'general') use ($company, $funds, $accounts) {
            $entry = JournalEntry::create([
                'company_id' => $company, 'fund_source_id' => $funds[$fund]->id, 'prefix' => 'GJ',
                'entry_number' => $number, 'entry_date' => '2026-12-31', 'type' => $type, 'amount' => '0.01', 'status' => 'posted',
            ]);
            foreach (['debit' => $debit, 'credit' => $credit] as $side => $account) {
                $entry->journalItems()->create(['account_id' => $accounts[$account]->id, 'type' => $side, 'amount' => '0.01']);
            }
        };
        $post(1, 'A', 'asset', 'revenue');
        $post(2, 'B', 'expense', 'asset');
        $count = AuditLog::count();
        $close = ['status' => 'closed', 'reason' => 'Year-end review'];
        $this->patchJson("$base/periods/{$period->id}/status", $close)->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson("$base/fiscal-years/$next/set-current", ['reason' => 'Annual rollover'])
            ->assertUnprocessable()->assertJsonValidationErrors('fiscal_year_id');
        $this->assertSame($count, AuditLog::count());
        $this->assertTrue($year->fresh()->is_current);
        $this->assertSame('soft_closed', $period->fresh()->status->value);
        $this->assertDatabaseCount('journal_entries', 2);
        $post(3, 'A', 'revenue', 'equity', 'closing');
        $post(4, 'B', 'equity', 'expense', 'closing');
        $this->patchJson("$base/periods/{$period->id}/status", $close)->assertOk();
        $this->assertSame('closed', $year->fresh()->status->value);
    }

    public function test_can_transition_period_status(): void
    {
        $fiscalYear = $this->createFiscalYear([
            'code' => 'FY2026',
            'name' => 'Fiscal Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => true,
        ]);

        $period = AccountingPeriod::query()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'period_number' => 1,
            'name' => 'Jan 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-01-31',
            'status' => 'open',
        ]);

        $softClose = $this->patchJson("/api/v1/accounting/period-management/periods/{$period->id}/status", [
            'status' => 'soft_closed',
        ]);

        $softClose->assertOk()
            ->assertJsonPath('data.start_date', '2026-01-01')
            ->assertJsonPath('data.end_date', '2026-01-31')
            ->assertJsonPath('data.status', 'soft_closed')
            ->assertJsonPath('data.lock_ap', true)
            ->assertJsonPath('data.lock_ar', true)
            ->assertJsonPath('data.lock_inventory', true);

        $close = $this->patchJson("/api/v1/accounting/period-management/periods/{$period->id}/status", [
            'status' => 'closed',
            'reason' => 'Reconciled and reviewed',
        ]);

        $close->assertOk()
            ->assertJsonPath('data.status', 'closed');
        $this->assertSame('Reconciled and reviewed', AuditLog::where('action', 'fiscal_year.auto_closed')->sole()->meta['reason']);

        $fiscalYear->refresh();
        $this->assertSame('closed', $fiscalYear->status->value);
        $this->assertFalse($fiscalYear->is_current);
        $this->assertNotNull($fiscalYear->closed_at);

        $invalid = $this->patchJson("/api/v1/accounting/period-management/periods/{$period->id}/status", [
            'status' => 'open',
        ]);

        $invalid->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }

    public function test_can_list_periods_filtered_by_fiscal_year_id(): void
    {
        $fiscalYearA = $this->createFiscalYear([
            'code' => 'FY2026',
            'name' => 'Fiscal Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => true,
        ]);

        $fiscalYearB = $this->createFiscalYear([
            'code' => 'FY2027',
            'name' => 'Fiscal Year 2027',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'is_current' => false,
        ]);

        AccountingPeriod::query()->create([
            'fiscal_year_id' => $fiscalYearA->id,
            'period_number' => 1,
            'name' => 'Jan 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-01-31',
            'status' => 'open',
        ]);

        AccountingPeriod::query()->create([
            'fiscal_year_id' => $fiscalYearB->id,
            'period_number' => 1,
            'name' => 'Jan 2027',
            'start_date' => '2027-01-01',
            'end_date' => '2027-01-31',
            'status' => 'open',
        ]);

        $res = $this->getJson("/api/v1/accounting/period-management/periods?fiscal_year_id={$fiscalYearA->id}&pageSize=10");

        $res->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.fiscal_year_id', $fiscalYearA->id);
    }

    public function test_can_list_periods_filtered_by_search(): void
    {
        $fiscalYearA = $this->createFiscalYear([
            'code' => 'FY2026',
            'name' => 'Fiscal Year 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_current' => true,
        ]);

        $fiscalYearB = $this->createFiscalYear([
            'code' => 'FY2027',
            'name' => 'Fiscal Year 2027',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'is_current' => false,
        ]);

        $periodA = AccountingPeriod::query()->create([
            'fiscal_year_id' => $fiscalYearA->id,
            'period_number' => 2,
            'name' => 'Feb 2026',
            'start_date' => '2026-02-01',
            'end_date' => '2026-02-28',
            'status' => 'open',
        ]);

        AccountingPeriod::query()->create([
            'fiscal_year_id' => $fiscalYearB->id,
            'period_number' => 3,
            'name' => 'Mar 2027',
            'start_date' => '2027-03-01',
            'end_date' => '2027-03-31',
            'status' => 'open',
        ]);

        $res = $this->getJson('/api/v1/accounting/period-management/periods?search=Feb%202026&pageSize=10');

        $res->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $periodA->id);
    }

    public function test_can_get_period_management_kpi(): void
    {
        $currentFiscalYear = $this->createFiscalYear([
            'code' => 'FY2099',
            'name' => 'Fiscal Year 2099',
            'start_date' => '2099-01-01',
            'end_date' => '2099-12-31',
            'is_current' => true,
        ]);

        for ($periodNumber = 1; $periodNumber <= 12; $periodNumber++) {
            AccountingPeriod::query()->create([
                'fiscal_year_id' => $currentFiscalYear->id,
                'period_number' => $periodNumber,
                'name' => Carbon::create(2099, $periodNumber, 1)->format('M Y'),
                'start_date' => Carbon::create(2099, $periodNumber, 1)->startOfMonth()->toDateString(),
                'end_date' => Carbon::create(2099, $periodNumber, 1)->endOfMonth()->toDateString(),
                'status' => $periodNumber <= 4 ? 'closed' : ($periodNumber === 5 ? 'soft_closed' : 'open'),
                'lock_ap' => $periodNumber <= 5,
                'lock_ar' => $periodNumber <= 5,
                'lock_inventory' => $periodNumber <= 5,
            ]);
        }

        $res = $this->getJson('/api/v1/accounting/period-management/kpi');
        $expectedDaysLeft = (int)max(0, Carbon::today()->diffInDays(Carbon::parse('2099-12-31'), false));

        $res->assertOk()
            ->assertJsonPath('data.current_fiscal_year.id', $currentFiscalYear->id)
            ->assertJsonPath('data.days_left_in_current_year', $expectedDaysLeft)
            ->assertJsonPath('data.closing_progress.closed_periods', 4)
            ->assertJsonPath('data.closing_progress.soft_closed_periods', 1)
            ->assertJsonPath('data.closing_progress.total_periods', 12)
            ->assertJsonPath('data.closing_progress.percentage', 33.33);
    }

    public function test_cannot_transition_period_to_non_closed_when_fiscal_year_is_closed(): void
    {
        $fiscalYear = $this->createFiscalYear([
            'code' => 'FY2024',
            'name' => 'Fiscal Year 2024',
            'start_date' => '2024-01-01',
            'end_date' => '2024-12-31',
            'is_current' => false,
            'status' => 'closed',
        ]);

        $period = AccountingPeriod::query()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'period_number' => 1,
            'name' => 'Jan 2024',
            'start_date' => '2024-01-01',
            'end_date' => '2024-01-31',
            'status' => 'closed',
            'lock_ap' => true,
            'lock_ar' => true,
            'lock_inventory' => true,
            'closed_at' => now(),
        ]);

        $res = $this->patchJson("/api/v1/accounting/period-management/periods/{$period->id}/status", [
            'status' => 'open',
        ]);

        $res->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }

    private function createFiscalYear(array $attributes): FiscalYear
    {
        $isCurrent = (bool)$attributes['is_current'];
        $status = $attributes['status'] ?? ($isCurrent ? 'open' : 'closed');

        return FiscalYear::query()->create([
            'tenant_id' => $this->company->id,
            'company_id' => $this->company->id,
            'code' => $attributes['code'],
            'name' => $attributes['name'],
            'start_date' => $attributes['start_date'],
            'end_date' => $attributes['end_date'],
            'status' => $status,
            'is_current' => $isCurrent,
        ]);
    }

    /**
     * @param array<int, string> $abilities
     */
    private function actingAsCompanyUser(array $abilities): Tenant
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user, $abilities, 'sanctum');

        return Tenant::create([
            'name' => 'Period Management Company '.$user->id,
            'slug' => 'period-management-company-'.$user->id,
            'status' => 'active',
            'timezone' => 'UTC',
            'owner_user_id' => $user->id,
        ]);
    }
}
