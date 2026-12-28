<?php

namespace Modules\Users\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class AppearanceApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/me/appearance';

    public function test_appearance_is_personal_even_before_company_setup(): void
    {
        $this->patchJson(self::URL, ['theme_mode' => 'dark'])->assertUnauthorized();
        $user = User::factory()->create();
        $other = User::factory()->create();
        Sanctum::actingAs($user, [], 'sanctum');
        $this->getJson('/api/me')->assertOk()->assertJsonPath('theme_mode', 'system');
        foreach (['dark', 'light', 'system'] as $mode) {
            $this->patchJson(self::URL, ['theme_mode' => $mode], ['X-Actor-ID' => (string) $user->id])
                ->assertOk()->assertExactJson(['data' => ['theme_mode' => $mode]]);
            $this->assertSame($mode, $user->fresh()->theme_mode);
            Sanctum::actingAs($user->fresh(), [], 'sanctum');
            $this->getJson('/api/me')->assertOk()->assertJsonPath('theme_mode', $mode);
        }
        $this->assertNull($other->fresh()->theme_mode);
    }

    public function test_retained_session_cannot_write_after_account_deactivation(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, [], 'sanctum');
        User::whereKey($user->id)->update(['status' => 'inactive']);
        $this->patchJson(self::URL, ['theme_mode' => 'dark'], ['X-Actor-ID' => (string) $user->id])->assertForbidden();
        $this->assertNull($user->fresh()->theme_mode);
    }

    public function test_stale_tabs_and_extra_parameters_cannot_write(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        Sanctum::actingAs($user, [], 'sanctum');
        $body = ['theme_mode' => 'dark'];
        $this->patchJson(self::URL, $body)->assertConflict();
        $this->patchJson(self::URL, $body, ['X-Actor-ID' => (string) $other->id])
            ->assertConflict()->assertHeader('X-Session-Changed', '1');
        $this->withHeader('X-Actor-ID', (string) $user->id);
        foreach ([[], ['theme_mode' => 'auto'], ['theme_mode' => ['dark']], $body + ['user_id' => $other->id],
            $body + ['currency_code' => 'PHP'], $body + ['company_id' => null]] as $invalid) {
            $this->patchJson(self::URL, $invalid)->assertUnprocessable();
        }
        $this->patchJson(self::URL.'?theme_mode=light', [])->assertUnprocessable();
        $this->assertNull($user->fresh()->theme_mode);
        $this->assertNull($other->fresh()->theme_mode);
    }
}
