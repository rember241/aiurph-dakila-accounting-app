<?php

namespace Modules\Users\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Users\Models\Role;
use Modules\Users\Models\Tenant;
use Modules\Users\Models\TenantMembership;
use Tests\TestCase;

class CrudAbilityEnforcementApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_routes_require_exact_create_write_and_delete_permissions(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $tenant = Tenant::create([
            'name' => 'CRUD Ability Tenant', 'slug' => 'crud-ability-tenant', 'owner_user_id' => $owner->id,
        ]);
        $membership = TenantMembership::create([
            'tenant_id' => $tenant->id, 'user_id' => $member->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $payload = [
            'key' => 'created-role', 'name' => 'Created Role', 'status' => 'active',
            'access_level' => 'write', 'permission_scope' => 'department',
            'module_permissions' => ['roles' => ['read']],
        ];
        $grant = function (string $verb) use ($tenant, $membership, $payload): void {
            $role = Role::create([
                ...$payload,
                'tenant_id' => $tenant->id,
                'key' => 'role-'.$verb,
                'name' => 'Role '.$verb,
                'module_permissions' => ['roles' => [$verb]],
            ]);
            $membership->roles()->sync([$role->id]);
        };

        Sanctum::actingAs($member, [], 'sanctum');
        $grant('create');
        $id = $this->postJson('/api/v1/roles', $payload)->assertCreated()
            ->assertJsonPath('data.key', 'created-role')->json('data.id');
        $url = '/api/v1/roles/'.$id;
        $this->putJson($url, ['name' => 'Blocked'])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();

        $grant('write');
        $this->postJson('/api/v1/roles', [...$payload, 'key' => 'blocked-role'])->assertForbidden();
        $this->putJson($url, ['name' => 'Write Allowed'])->assertOk()->assertJsonPath('data.name', 'Write Allowed');
        $this->deleteJson($url)->assertForbidden();

        $grant('delete');
        $this->putJson($url, ['name' => 'Blocked'])->assertForbidden();
        $this->deleteJson($url)->assertOk()->assertJsonPath('message', 'Role deleted');
    }
}
