<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\JournalEntries\JournalNumber;
use Modules\Users\Models\Company;
use Tests\TestCase;

class JournalNumberManagementTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/journal-numbers';

    private const DATA = ['name' => 'Adjustments', 'prefix' => 'AJ', 'status' => 'active', 'resetInterval' => 'monthly'];

    private string $company;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $this->company = $this->company($user);
        $user->forceFill(['company_id' => $this->company])->save();
        Sanctum::actingAs($user, [], 'sanctum');
        $this->withHeader('X-Tenant-ID', $this->company);
    }

    private function company(User $owner): string
    {
        return Company::create([
            'name' => 'Test '.$owner->id, 'slug' => 'test-'.$owner->id, 'owner_user_id' => $owner->id,
            'status' => 'active', 'timezone' => 'UTC',
        ])->id;
    }

    private function series(array $attributes = []): JournalNumber
    {
        return JournalNumber::forceCreate($attributes + [
            'company_id' => $this->company, 'name' => 'Adjustments', 'prefix' => 'AJ',
        ]);
    }

    public function test_scope_applies_to_both_lists_create_edit_and_delete(): void
    {
        $foreign = $this->series(['company_id' => $this->company(User::factory()->create())]);
        $invoice = $this->series(['document_type' => 'sales_invoice']);
        $this->postJson(self::URL, self::DATA + ['company_id' => $foreign->company_id, 'document_type' => 'sales_invoice'])->assertCreated();
        $local = JournalNumber::where('company_id', $this->company)->where('document_type', 'journal_entry')->sole();
        $this->series(['prefix' => 'OTHER', 'status' => 'inactive']);
        $this->getJson(self::URL.'?search=aj')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $local->id);
        $this->getJson(self::URL.'?is_paginated=false')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $local->id);
        foreach ([$foreign, $invoice] as $hidden) {
            $this->patchJson(self::URL.'/'.$hidden->id, self::DATA)->assertNotFound();
            $this->deleteJson(self::URL.'/'.$hidden->id)->assertNotFound();
            $this->assertModelExists($hidden);
        }
        $this->patchJson(self::URL.'/'.$local->id, ['prefix' => 'NEW'] + self::DATA)->assertOk();
        $this->assertSame('NEW', $local->refresh()->prefix);
        $this->deleteJson(self::URL.'/'.$local->id)->assertOk();
        $this->assertModelMissing($local);
    }

    public function test_flag_or_advanced_counter_protects_identity_but_allows_disabling_and_metadata_changes(): void
    {
        foreach ([['is_used' => true], ['starting_number' => 42]] as $index => $attributes) {
            $prefix = "AJ$index";
            $series = $this->series(['prefix' => $prefix] + $attributes);
            $url = self::URL.'/'.$series->id;
            $this->patchJson($url, self::DATA)->assertUnprocessable()->assertJsonValidationErrors('prefix');
            $this->deleteJson($url)->assertUnprocessable();
            $this->patchJson($url, [
                'prefix' => $prefix, 'name' => 'Retired', 'status' => 'inactive', 'startingNumber' => 1, 'isUsed' => false,
            ] + self::DATA)->assertOk();
            $this->assertDatabaseHas('journal_numbers', [
                'id' => $series->id, 'prefix' => $prefix, 'deleted_at' => null, 'reset_interval' => 'monthly',
                'name' => 'Retired', 'status' => 'inactive', 'starting_number' => $attributes['starting_number'] ?? 1,
            ]);
        }
        $this->assertDatabaseCount('journal_numbers', 2);
        $this->getJson(self::URL)->assertJsonPath('data.0.isUsed', true)->assertJsonPath('data.1.isUsed', true);
        $this->getJson(self::URL.'?is_paginated=false')->assertJsonCount(0, 'data');
    }

    public function test_history_protects_stale_series_and_reserves_orphan_prefixes(): void
    {
        $fund = FundSource::create(['company_id' => $this->company, 'name' => 'General']);
        JournalEntry::create([
            'company_id' => $this->company, 'prefix' => 'AJ', 'entry_number' => 8, 'entry_date' => '2026-01-01',
            'fund_source_id' => $fund->id, 'type' => 'general', 'amount' => 10, 'status' => 'void',
        ]);
        $this->postJson(self::URL, ['prefix' => 'aj'] + self::DATA)->assertUnprocessable()->assertJsonValidationErrors('prefix');
        $other = $this->series(['prefix' => 'NEW']);
        $this->patchJson(self::URL.'/'.$other->id, self::DATA)->assertUnprocessable();
        $series = $this->series();
        $this->getJson(self::URL.'?search=AJ')->assertJsonPath('data.0.isUsed', true);
        $url = self::URL.'/'.$series->id;
        $this->deleteJson($url)->assertUnprocessable();
        $this->patchJson($url, ['prefix' => 'RENAME'] + self::DATA)->assertUnprocessable();
        $this->patchJson($url, ['status' => 'inactive'] + self::DATA)->assertOk();
        $this->assertSame('inactive', $series->refresh()->status);
        $this->assertTrue((bool) $series->is_used);
        $this->assertSame(1, (int) $series->starting_number);
    }

    public function test_archived_prefix_is_reserved_and_not_manageable(): void
    {
        $archived = $this->series();
        $archived->delete();
        $other = $this->series(['prefix' => 'NEW']);
        $this->postJson(self::URL, self::DATA)->assertUnprocessable()->assertJsonValidationErrors('prefix');
        $this->patchJson(self::URL.'/'.$other->id, ['prefix' => 'aj'] + self::DATA)->assertUnprocessable();
        $this->patchJson(self::URL.'/'.$archived->id, self::DATA)->assertNotFound();
        $this->deleteJson(self::URL.'/'.$archived->id)->assertNotFound();
        $this->assertSoftDeleted($archived);
    }
}
