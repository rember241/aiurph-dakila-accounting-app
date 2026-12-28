<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Users\Models\Company;
use Tests\TestCase;

class FreeAccountingBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private const DEFAULTS = '/api/v1/accounting/settings/defaults';

    private function owner(string $slug): Company
    {
        $user = User::factory()->create();
        $company = Company::create(['owner_user_id' => $user->id, 'slug' => $slug, 'name' => $slug, 'status' => 'active', 'timezone' => 'UTC']);
        $user->forceFill(['company_id' => $company->id])->save();
        Sanctum::actingAs($user, [], 'sanctum');

        return $company;
    }

    public function test_the_free_profile_never_mounts_paid_routes(): void
    {
        $this->assertSame('free_accounting', config('module_availability.profile'));
        $paths = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri());
        $this->assertContains('api/v1/fund-overview', $paths);
        $this->assertSame([], $paths->filter(fn ($path) => preg_match(
            '~^api/v1/(?:accounting/)?(?:fixed-assets|bank-reconciliation|aging|close-checklist|sales-invoices|customers|expenses|inventories|inventory|cheque-disbursements|cheque-books|cheque-templates|users|org-units|settings/defaults|settings/user|settings/company/logo)(?:/|$)~',
            $path
        ))->values()->all());
        $this->owner('local');
        $this->getJson(self::DEFAULTS)->assertNotFound();
        $this->patchJson(self::DEFAULTS, [])->assertNotFound();
    }

    public function test_clean_install_has_no_paid_schema_or_posting_assignments(): void
    {
        foreach (['accounting_defaults', 'cheque_books', 'cheque_disbursements', 'sales_invoices', 'customers', 'expenses', 'inventory_items'] as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        $this->assertSame([], preg_grep('/^default_.*_account_id$|^(invoice|document)_/', Schema::getColumnListing('tenants')));
    }

    public function test_archived_references_cannot_be_cleared_by_account_deletion(): void
    {
        Schema::table('tenants', fn ($table) => $table->uuid('default_bank_receipt_account_id')->nullable());
        Schema::create('accounting_defaults', fn ($table) => $table->uuid('sales_income_account_id'));
        $other = $this->owner('other');
        $company = $this->owner('local');
        $account = Account::factory()->create(['company_id' => $company->id, 'is_system' => false]);
        $path = '/api/v1/accounts/'.$account->id;
        DB::table('tenants')->where('id', $other->id)->update(['default_bank_receipt_account_id' => $account->id]);
        $this->deleteJson($path)->assertConflict()->assertDontSee($other->id);
        $this->assertSame($account->id, $other->fresh()->default_bank_receipt_account_id);

        $legacy = Account::factory()->create(['company_id' => $company->id, 'is_system' => false]);
        DB::table('accounting_defaults')->insert(['sales_income_account_id' => $legacy->id]);
        $this->deleteJson('/api/v1/accounts/'.$legacy->id)->assertConflict();
        $this->assertDatabaseHas('accounting_defaults', ['sales_income_account_id' => $legacy->id]);
    }

    public function test_changed_actor_and_company_cannot_write_or_export_from_a_stale_tab(): void
    {
        $other = $this->owner('other');
        $company = $this->owner('local');
        $correct = ['X-Browser-Session' => '1', 'X-Company-ID' => $company->id, 'X-Actor-ID' => (string) $company->owner_user_id];
        $range = '?date_from=2026-02-01&date_to=2026-02-28';
        $report = $this->getJson('/api/v1/fund-overview'.$range, $correct)->assertOk();
        $expected = ['X-Report-Version' => $report->headers->get('X-Report-Version')];
        $before = DB::table('audit_logs')->count();
        foreach ([
            ['X-Actor-ID' => (string) $other->owner_user_id] + $correct,
            ['X-Company-ID' => $other->id] + $correct,
            ['X-Tenant-ID' => $other->id] + $correct,
            array_diff_key($correct, ['X-Actor-ID' => true]),
            array_diff_key($correct, ['X-Company-ID' => true]),
        ] as $stale) {
            $this->postJson('/api/v1/fund-sources', ['name' => 'Not created', 'status' => 'active'], $stale)
                ->assertConflict()->assertHeader('X-Session-Changed', '1');
            $this->getJson('/api/v1/fund-overview/download'.$range, $stale + $expected)
                ->assertConflict()->assertHeaderMissing('Content-Disposition');
        }
        $this->assertDatabaseCount('fund_sources', 0);
        $this->assertDatabaseCount('audit_logs', $before);
    }

    public function test_search_pages_are_company_scoped_and_never_return_inactive_picker_options(): void
    {
        $other = $this->owner('other');
        $company = $this->owner('local');
        FundSource::create(['company_id' => $other->id, 'name' => 'Grant private', 'status' => 'active']);
        foreach (range(1, 6) as $i) {
            FundSource::create(['company_id' => $company->id, 'name' => "Grant $i", 'status' => $i === 6 ? 'inactive' : 'active']);
        }
        $this->getJson('/api/v1/fund-sources?search=grANT&per_page=5&page=2')->assertOk()
            ->assertJsonPath('meta.total', 6)->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Grant 6');
        $this->getJson('/api/v1/fund-sources?is_paginated=0')->assertOk()->assertJsonCount(5, 'data')
            ->assertDontSee('Grant 6')->assertDontSee('private');
    }
}
