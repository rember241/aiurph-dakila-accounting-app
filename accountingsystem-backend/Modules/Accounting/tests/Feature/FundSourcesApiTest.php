<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Users\Models\Company;
use Tests\TestCase;

class FundSourcesApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_a_fund_source_returns_201_and_writes_an_audit_entry(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        $this->withHeaders($headers)
            ->postJson('/api/v1/fund-sources', [
                'name' => 'General Fund',
                'status' => 'active',
            ])
            ->assertCreated()
            ->assertJsonPath('data.message', 'Fund source "General Fund" created successfully.');

        $fundSource = FundSource::query()->where('company_id', $company->getKey())->firstOrFail();

        $this->assertDatabaseHas('fund_sources', [
            'id' => $fundSource->getKey(),
            'company_id' => $company->getKey(),
            'name' => 'General Fund',
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'fund_source.created',
            'auditable_id' => (string) $fundSource->getKey(),
        ]);
    }

    public function test_fund_source_names_are_unique_per_company_ignoring_case_and_whitespace(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'General Fund',
            'status' => 'active',
        ]);

        $this->withHeaders($headers)
            ->postJson('/api/v1/fund-sources', [
                'name' => '  general   FUND ',
                'status' => 'active',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');

        $this->assertSame(1, FundSource::query()->count());
    }

    public function test_renaming_a_used_fund_source_updates_it_in_place_and_keeps_journal_history_linked(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        $fundSource = FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'Cash',
            'status' => 'active',
        ]);

        $entry = $this->createJournalEntry($company, $fundSource);

        $this->withHeaders($headers)
            ->patchJson("/api/v1/fund-sources/{$fundSource->getKey()}", [
                'name' => 'Operating Cash',
                'status' => 'active',
            ])
            ->assertOk();

        $this->assertSame(1, FundSource::query()->count());

        $this->assertDatabaseHas('fund_sources', [
            'id' => $fundSource->getKey(),
            'name' => 'Operating Cash',
            'deleted_at' => null,
        ]);

        $this->assertSame((string) $fundSource->getKey(), (string) $entry->fresh()->fund_source_id);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'fund_source.updated',
            'auditable_id' => (string) $fundSource->getKey(),
        ]);
    }

    public function test_renaming_to_an_existing_name_is_rejected(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'Cash',
            'status' => 'active',
        ]);

        $fundSource = FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'Petty Cash',
            'status' => 'active',
        ]);

        $this->withHeaders($headers)
            ->patchJson("/api/v1/fund-sources/{$fundSource->getKey()}", [
                'name' => 'cash',
                'status' => 'active',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_index_exposes_usage_counts_and_hides_inactive_funds_from_pickers(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        $used = FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'General Fund',
            'status' => 'active',
        ]);

        FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'Closed Fund',
            'status' => 'inactive',
        ]);

        $this->createJournalEntry($company, $used);

        $this->withHeaders($headers)
            ->getJson('/api/v1/fund-sources?is_paginated=true')
            ->assertOk()
            ->assertJsonFragment([
                'name' => 'General Fund',
                'usageCount' => 1,
            ]);

        $this->withHeaders($headers)
            ->getJson('/api/v1/fund-sources?is_paginated=false')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'General Fund');
    }

    public function test_a_fund_source_used_by_journal_entries_cannot_be_deleted(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        $fundSource = FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'General Fund',
            'status' => 'active',
        ]);

        $this->createJournalEntry($company, $fundSource);

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/fund-sources/{$fundSource->getKey()}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fund_source');

        $this->assertDatabaseHas('fund_sources', [
            'id' => $fundSource->getKey(),
        ]);
    }

    public function test_an_unused_fund_source_can_still_be_deleted(): void
    {
        [$company, $headers] = $this->actingAsCompanyOwner();

        $fundSource = FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'Unused Fund',
            'status' => 'active',
        ]);

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/fund-sources/{$fundSource->getKey()}")
            ->assertOk()
            ->assertJsonPath('message', 'Fund source deleted successfully');

        $this->assertDatabaseMissing('fund_sources', [
            'id' => $fundSource->getKey(),
        ]);
    }

    private function createJournalEntry(Company $company, FundSource $fundSource): JournalEntry
    {
        return JournalEntry::query()->create([
            'company_id' => $company->getKey(),
            'entry_date' => '2026-01-10',
            'prefix' => 'JE',
            'entry_number' => 1,
            'fund_source_id' => $fundSource->getKey(),
            'type' => 'general',
            'status' => 'posted',
            'amount' => 100,
        ]);
    }

    /**
     * @return array{0: Company, 1: array<string, string>}
     */
    private function actingAsCompanyOwner(): array
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user, [], 'sanctum');

        $company = Company::create([
            'name' => 'Fund Source Test Company '.$user->id,
            'slug' => 'fund-source-test-company-'.$user->id,
            'status' => 'active',
            'timezone' => 'UTC',
            'owner_user_id' => $user->getKey(),
        ]);

        $user->forceFill(['company_id' => $company->getKey()])->save();

        return [
            $company,
            [
                'X-Company-ID' => (string) $company->getKey(),
            ],
        ];
    }
}
