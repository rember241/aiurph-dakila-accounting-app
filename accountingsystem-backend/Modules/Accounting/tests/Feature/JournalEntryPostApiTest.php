<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\JournalEntries\JournalNumber;
use Modules\Users\Models\Tenant;
use Tests\Support\CreatesAccountingPeriods;
use Tests\TestCase;

class JournalEntryPostApiTest extends TestCase
{
    use CreatesAccountingPeriods, RefreshDatabase;

    public function test_company_scoped_journal_entry_can_be_posted_with_journal_write(): void
    {
        [$company, $headers] = $this->actingAsJournalWriter('journal-post-a', ['journal.write']);
        $entry = $this->draftEntry($company);

        $response = $this->withHeaders($headers)
            ->patchJson("/api/v1/journal-entries/{$entry->getKey()}/post");

        $response->assertOk()
            ->assertJsonPath('data.id', (string) $entry->getKey())
            ->assertJsonPath('message', 'Journal Entry #JE-1 posted');

        $this->assertDatabaseHas('journal_entries', [
            'id' => $entry->getKey(),
            'company_id' => $company->getKey(),
            'status' => 'posted',
        ]);
    }

    public function test_company_scoped_journal_entry_can_be_posted_with_accounting_write_compatibility(): void
    {
        [$company, $headers] = $this->actingAsJournalWriter('journal-post-b', ['accounting.write']);
        $entry = $this->draftEntry($company);

        $response = $this->withHeaders($headers)
            ->patchJson("/api/v1/journal-entries/{$entry->getKey()}/post");

        $response->assertOk()
            ->assertJsonPath('data.id', (string) $entry->getKey())
            ->assertJsonPath('message', 'Journal Entry #JE-1 posted');

        $this->assertDatabaseHas('journal_entries', [
            'id' => $entry->getKey(),
            'company_id' => $company->getKey(),
            'status' => 'posted',
        ]);
    }

    public function test_empty_stale_or_unbalanced_old_drafts_cannot_be_posted(): void
    {
        [$company, $headers] = $this->actingAsJournalWriter('journal-invalid', ['journal.write']);
        $entry = $this->draftEntry($company);
        $path = "/api/v1/journal-entries/{$entry->id}/post";
        $this->withHeaders($headers);
        $entry->update(['amount' => 249]);
        $this->patchJson($path)->assertUnprocessable();
        $entry->update(['amount' => 250]);
        $entry->journalItems()->where('type', 'credit')->update(['amount' => '249.99']);
        $this->patchJson($path)->assertUnprocessable();
        $entry->journalItems()->delete();
        $this->patchJson($path)->assertUnprocessable();
        $this->assertSame('draft', $entry->fresh()->status);
    }

    /**
     * @param  array<int, string>  $abilities
     * @return array{0: Tenant, 1: array<string, string>}
     */
    private function actingAsJournalWriter(string $slug, array $abilities): array
    {
        $user = User::factory()->create([
            'company_id' => null,
        ]);

        $company = Tenant::create([
            'name' => 'Journal Post '.strtoupper($slug),
            'slug' => $slug,
            'status' => 'active',
            'timezone' => 'UTC',
            'owner_user_id' => $user->getKey(),
        ]);

        $user->forceFill(['company_id' => $company->getKey()])->save();
        $this->openPeriod($company, '2046-02-10');

        Sanctum::actingAs($user, $abilities, 'sanctum');

        return [$company, [
            'X-Company-ID' => (string) $company->getKey(),
        ]];
    }

    private function draftEntry(Tenant $company): JournalEntry
    {
        $fundSource = FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'Operating Cash',
            'status' => 'active',
        ]);

        JournalNumber::query()->create([
            'company_id' => $company->id, 'name' => 'Journal', 'prefix' => 'JE',
            'status' => 'active', 'reset_interval' => 'yearly',
        ])->forceFill(['starting_number' => 2, 'is_used' => true])->save();
        $entry = JournalEntry::query()->create([
            'company_id' => $company->getKey(),
            'org_unit_id' => null,
            'prefix' => 'JE',
            'entry_number' => 1,
            'entry_date' => '2046-02-10',
            'fund_source_id' => $fundSource->getKey(),
            'reference_number' => 'REF-POST-1',
            'type' => 'general',
            'status' => 'draft',
            'notes' => 'Post me',
            'amount' => 250,
        ]);
        foreach (['debit', 'credit'] as $type) {
            $account = Account::factory()->create([
                'company_id' => $company->id, 'tenant_id' => $company->id,
                'type' => 'asset', 'status' => 'active', 'is_posting' => true,
            ]);
            $entry->journalItems()->create(['account_id' => $account->id, 'type' => $type, 'amount' => '250.00']);
        }

        return $entry;
    }
}
