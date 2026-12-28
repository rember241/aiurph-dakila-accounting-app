<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Users\Models\Company;
use Modules\Users\Models\Role;
use Modules\Users\Models\TenantMembership;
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
            '~^api/v1/(?:accounting/)?(?:fixed-assets|bank-reconciliation|aging|close-checklist|sales-invoices|customers|expenses|inventories|inventory|cheque-disbursements)(?:/|$)~',
            $path
        ))->values()->all());
    }

    public function test_defaults_belong_to_the_current_company_and_rejected_changes_have_no_effect(): void
    {
        $other = $this->owner('other');
        $foreign = Account::factory()->create(['company_id' => $other->id, 'type' => 'asset', 'status' => 'active', 'is_posting' => true]);
        $company = $this->owner('local');
        $local = Account::factory()->create(['company_id' => $company->id, 'type' => 'asset', 'status' => 'active', 'is_posting' => true]);
        $key = 'accounts_receivable_account_id';
        $this->getJson(self::DEFAULTS)->assertOk()->assertJsonPath('data.'.$key, null);
        $this->patchJson(self::DEFAULTS, [$key => $local->id])->assertOk()
            ->assertJsonPath('data.accounts_receivable_account.name', $local->name);
        $this->assertDatabaseHas('audit_logs', ['action' => 'accounting_defaults.updated', 'tenant_id' => $company->id]);
        $audits = DB::table('audit_logs')->count();
        foreach ([[$key => $foreign->id], [$key => null, 'cogs_account_id' => $local->id]] as $attempt) {
            $this->patchJson(self::DEFAULTS, $attempt)->assertUnprocessable();
            $this->assertDatabaseCount('audit_logs', $audits);
            $this->getJson(self::DEFAULTS)->assertOk()->assertJsonPath('data.'.$key, $local->id)->assertDontSee($foreign->id);
        }
        $this->assertNull($other->fresh()->default_accounts_receivable_account_id);
        $company->forceFill(['default_accounts_receivable_account_id' => $foreign->id])->save();
        $this->getJson(self::DEFAULTS)->assertOk()->assertJsonPath('data.'.$key, null)
            ->assertJsonPath('data.review_required.0', $key)->assertDontSee($foreign->id);
        $this->getJson('/api/v1/settings/company')->assertOk()->assertJsonPath('data.default_'.$key, null)
            ->assertDontSee($foreign->id)->assertDontSee($foreign->name);
        $other->forceFill(['default_accounts_receivable_account_id' => $local->id])->save();
        $this->deleteJson('/api/v1/accounts/'.$local->id)->assertConflict()->assertDontSee($other->id);
        $this->assertSame($local->id, $other->fresh()->default_accounts_receivable_account_id);
        $this->assertDatabaseCount('audit_logs', $audits);
    }

    public function test_patching_defaults_requires_both_read_and_write_access(): void
    {
        $company = $this->owner('local');
        $account = Account::factory()->create(['company_id' => $company->id, 'type' => 'asset', 'status' => 'active', 'is_posting' => true]);
        $company->forceFill(['default_accounts_receivable_account_id' => $account->id])->save();
        $member = User::factory()->create(['company_id' => $company->id]);
        $membership = TenantMembership::create([
            'tenant_id' => $company->id, 'user_id' => $member->id, 'status' => 'active',
            'invited_by_user_id' => $company->owner_user_id, 'joined_at' => now(),
        ]);
        $role = Role::create([
            'tenant_id' => $company->id, 'system_generated' => false, 'key' => 'defaults-access',
            'name' => 'Defaults access', 'department' => 'Finance', 'status' => 'active',
            'access_level' => 'write', 'permission_scope' => 'department', 'module_permissions' => ['accounting' => ['write']],
        ]);
        $membership->roles()->attach($role->id);
        Sanctum::actingAs($member, [], 'sanctum');
        $this->withHeader('X-Company-ID', $company->id);
        $auditCount = DB::table('audit_logs')->count();
        $clear = ['accounts_receivable_account_id' => null];
        $this->getJson(self::DEFAULTS)->assertForbidden();
        foreach ([[], $clear] as $payload) {
            $this->patchJson(self::DEFAULTS, $payload)->assertForbidden()->assertDontSee($account->id)->assertDontSee($account->name);
        }
        $role->update(['module_permissions' => ['accounting' => ['read']]]);
        $this->getJson(self::DEFAULTS)->assertOk()->assertJsonPath('data.accounts_receivable_account_id', $account->id);
        $this->patchJson(self::DEFAULTS, $clear)->assertForbidden();
        $this->assertDatabaseCount('audit_logs', $auditCount);
        $this->assertSame($account->id, $company->fresh()->default_accounts_receivable_account_id);
        $role->update(['module_permissions' => ['accounting' => ['read', 'write']]]);
        $this->patchJson(self::DEFAULTS, $clear)->assertOk()->assertJsonPath('data.accounts_receivable_account_id', null);
        $this->assertNull($company->fresh()->default_accounts_receivable_account_id);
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
