<?php

namespace Modules\Users\Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditLogService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Users\Models\Company;
use Modules\Users\Models\Role;
use Modules\Users\Models\TenantMembership;
use RuntimeException;
use Tests\TestCase;

final class SettingsApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/settings/company';

    private User $owner;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->company = Company::create([
            'owner_user_id' => $this->owner->id, 'name' => 'Profile A', 'slug' => 'profile-a',
            'timezone' => 'Asia/Manila', 'phone' => '1234',
        ]);
    }

    private function headersFor(User $actor): array
    {
        return [
            'X-Actor-ID' => (string) $actor->id,
            'X-Company-ID' => $this->company->id,
            'X-Company-Version' => $this->getJson(self::URL)->assertOk()->json('data.version'),
        ];
    }

    public function test_owner_can_read_patch_and_reload_only_profile_fields_with_redacted_audit(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $headers = $this->headersFor($this->owner);
        $this->getJson(self::URL)->assertExactJson(['data' => [
            'id' => $this->company->id, 'name' => 'Profile A', 'display_name' => null,
            'email' => null, 'address' => null, 'phone' => '1234', 'timezone' => 'Asia/Manila',
            'version' => $headers['X-Company-Version'], 'can_edit' => true,
        ]]);

        $changes = [
            'name' => 'Updated Profile', 'display_name' => 'Example Display', 'phone' => null,
            'email' => 'test@example.org', 'address' => 'Example Road',
        ];
        $saved = $this->patchJson(self::URL, $changes, $headers)->assertOk()->assertJson(['data' => $changes]);
        $this->assertNotSame($headers['X-Company-Version'], $saved->json('data.version'));
        $this->getJson(self::URL)->assertExactJson($saved->json());
        $this->getJson('/api/v1/company')->assertJsonPath('data.name', 'Updated Profile');

        $audit = AuditLog::query()->where('action', 'company_settings.updated')->sole();
        $this->assertSame($this->company->id, $audit->tenant_id);
        $this->assertSame($this->company->id, $audit->auditable_id);
        $this->assertSame((string) $this->owner->id, (string) $audit->user_id);
        $this->assertNull($audit->before);
        $this->assertNull($audit->after);
        $this->assertEqualsCanonicalizing(array_keys($changes), $audit->meta['changed_fields']);
        foreach (['Profile A', '1234', ...array_filter($changes)] as $value) {
            $this->assertStringNotContainsString($value, json_encode($audit->meta, JSON_THROW_ON_ERROR));
        }
    }

    public function test_partial_edit_preserves_archived_columns_omitted_fields_and_other_companies(): void
    {
        $archived = [
            'default_sales_income_account_id' => (string) Str::uuid(),
            'default_cash_receipt_account_id' => (string) Str::uuid(),
            'invoice_header_title' => 'Historical title',
            'document_footer_text' => 'Historical footer',
            'logo_path' => 'private/old-logo.png',
            'logo_updated_at' => '2026-01-01 10:30:00',
        ];
        Schema::table('tenants', function (Blueprint $table) use ($archived): void {
            foreach (array_keys($archived) as $column) {
                $table->string($column)->nullable();
            }
        });
        DB::table('tenants')->where('id', $this->company->id)->update($archived);
        $other = Company::create([
            'name' => 'Profile B', 'slug' => 'profile-b', 'owner_user_id' => User::factory()->create()->id,
        ]);
        $original = $other->fresh()->getAttributes();
        $before = $this->company->fresh()->getAttributes();
        Sanctum::actingAs($this->owner, [], 'sanctum');

        foreach ([self::URL, '/api/v1/company', '/api/v1/tenants/'.$this->company->id] as $url) {
            $data = $this->getJson($url)->assertOk()->json('data');
            $this->assertSame([], array_intersect_key($data, $archived));
        }
        $this->assertSame([], array_intersect_key($this->company->fresh()->toArray(), $archived));
        $this->assertInstanceOf(\DateTimeInterface::class, $this->company->fresh()->logo_updated_at);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('company.name', 'Profile A');
        $saved = $this->patchJson(self::URL, ['name' => 'New name'], $this->headersFor($this->owner))->assertOk();
        $this->assertSame([], array_intersect_key($saved->json('data'), $archived));
        $after = $this->company->fresh()->getAttributes();
        $this->assertSame('New name', $after['name']);
        unset($before['name'], $before['updated_at'], $after['name'], $after['updated_at']);
        $this->assertSame($before, $after);
        $this->assertSame($original, $other->fresh()->getAttributes());
    }

    public function test_only_accounting_readers_can_view_and_even_a_legacy_admin_cannot_edit(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->patchJson(self::URL, ['name' => 'Blocked'])->assertUnauthorized();
        $member = User::factory()->create();
        $membership = TenantMembership::create([
            'tenant_id' => $this->company->id, 'user_id' => $member->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $legacy = ['settings' => ['read', 'write'], 'users' => ['write']];
        $role = Role::create([
            'key' => 'admin', 'name' => 'Admin', 'tenant_id' => $this->company->id, 'status' => 'active',
            'access_level' => 'write', 'permission_scope' => 'global', 'module_permissions' => $legacy,
        ]);
        $membership->roles()->attach($role->id);
        Sanctum::actingAs($member, ['*'], 'sanctum');
        $this->getJson(self::URL)->assertForbidden();
        $this->patchJson(self::URL, ['name' => 'Blocked'])->assertForbidden();

        $role->update(['module_permissions' => [...$legacy, 'accounting' => ['read', 'write']]]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->patchJson(self::URL, ['name' => 'Blocked'])->assertForbidden();
        $this->patchJson(self::URL, ['name' => 'Blocked'], $this->headersFor($member))->assertForbidden();
        $this->assertSame('Profile A', $this->company->fresh()->name);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'company_settings.updated']);
    }

    public function test_rejects_missing_forged_or_stale_context_without_mutation(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $headers = $this->headersFor($this->owner);
        $changes = ['name' => 'Blocked'];
        foreach (['X-Actor-ID', 'X-Company-ID'] as $key) {
            $this->patchJson(self::URL, $changes, array_diff_key($headers, [$key => true]))->assertStatus(409);
        }
        foreach (['X-Actor-ID' => '99999', 'X-Company-ID' => (string) Str::uuid(), 'X-Tenant-ID' => (string) Str::uuid()] as $key => $value) {
            $this->patchJson(self::URL, $changes, [...$headers, $key => $value])->assertStatus(409);
        }
        $this->patchJson(self::URL, $changes, array_diff_key($headers, ['X-Company-Version' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('X-Company-Version');
        $this->company->update(['phone' => '9999']);
        $this->patchJson(self::URL, $changes, $headers)->assertStatus(409)->assertHeaderMissing('X-Session-Changed');
        $this->assertSame('Profile A', $this->company->fresh()->name);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'company_settings.updated']);
    }

    public function test_invalid_unexpected_and_read_only_fields_are_rejected_not_ignored(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $headers = $this->headersFor($this->owner);
        foreach (['timezone', 'owner_user_id', 'company_id', 'tenant_id', 'default_cogs_account_id', 'version', 'can_edit', 'unknown'] as $field) {
            $this->patchJson(self::URL, ['name' => 'Blocked', $field => null], $headers)->assertUnprocessable();
        }
        $this->patchJson(self::URL, [], $headers)->assertUnprocessable();
        $this->patchJson(self::URL.'?name=Blocked', ['phone' => '123'], $headers)->assertUnprocessable();
        $invalid = ['name' => ' ', 'display_name' => [], 'email' => 'invalid', 'phone' => 'abc', 'address' => str_repeat('A', 501)];
        $this->patchJson(self::URL, $invalid, $headers)->assertUnprocessable()->assertJsonValidationErrors(array_keys($invalid));
        $this->assertSame('Profile A', $this->company->fresh()->name);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'company_settings.updated']);
    }

    public function test_audit_failure_rolls_back_the_profile_edit(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->mock(AuditLogService::class)->shouldReceive('recordCompanyScoped')->once()
            ->andThrow(new RuntimeException('Audit unavailable'));
        $this->patchJson(self::URL, ['name' => 'Blocked'], $this->headersFor($this->owner))->assertStatus(500);
        $this->assertSame('Profile A', $this->company->fresh()->name);
    }
}
