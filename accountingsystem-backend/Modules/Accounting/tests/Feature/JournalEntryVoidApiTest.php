<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Users\Models\Role;
use Modules\Users\Models\Tenant;
use Modules\Users\Models\TenantMembership;
use Tests\Support\CreatesAccountingPeriods;
use Tests\TestCase;

class JournalEntryVoidApiTest extends TestCase
{
    use CreatesAccountingPeriods, RefreshDatabase;

    public function test_company_scoped_journal_entry_can_be_voided(): void
    {
        [$company, $headers] = $this->actingAsJournalWriter('journal-void-a');

        $fundSource = FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'Operating Cash',
            'status' => 'active',
        ]);

        $entry = JournalEntry::query()->create([
            'company_id' => $company->getKey(),
            'org_unit_id' => null,
            'prefix' => 'JE',
            'entry_number' => 1,
            'entry_date' => '2046-02-10',
            'fund_source_id' => $fundSource->getKey(),
            'reference_number' => 'REF-VOID-1',
            'type' => 'general',
            'status' => 'posted',
            'notes' => 'Void me',
            'amount' => 250,
        ]);
        $path = "/api/v1/journal-entries/{$entry->getKey()}/void";
        $this->withHeaders($headers)->patchJson($path)->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertSame('posted', $entry->fresh()->status);
        foreach (['debit', 'credit'] as $side) {
            $account = Account::factory()->create(['company_id' => $company->id, 'tenant_id' => $company->id]);
            $entry->journalItems()->create(['account_id' => $account->id, 'type' => $side, 'amount' => 250]);
        }

        $response = $this->patchJson($path);

        $response->assertOk()
            ->assertJsonPath('data.id', (string) $entry->getKey())
            ->assertJsonPath('message', 'Journal Entry #JE-1 voided');

        $this->assertDatabaseHas('journal_entries', [
            'id' => $entry->getKey(),
            'company_id' => $company->getKey(),
            'status' => 'void',
        ]);
    }

    public function test_sales_invoice_generated_journal_entry_cannot_be_manually_voided(): void
    {
        [$company, $headers] = $this->actingAsJournalWriter('journal-void-sales-source');

        $fundSource = FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'Operating Cash',
            'status' => 'active',
        ]);

        $entry = JournalEntry::query()->create([
            'company_id' => $company->getKey(),
            'org_unit_id' => null,
            'prefix' => 'JE',
            'entry_number' => 2,
            'entry_date' => '2046-02-10',
            'fund_source_id' => $fundSource->getKey(),
            'reference_number' => 'SI-VOID-BLOCK',
            'type' => 'general',
            'status' => 'posted',
            'notes' => 'Generated from invoice',
            'amount' => 500,
        ]);
        foreach (['debit', 'credit'] as $side) {
            $account = Account::factory()->create(['company_id' => $company->id, 'tenant_id' => $company->id]);
            $entry->journalItems()->create(['account_id' => $account->id, 'type' => $side, 'amount' => 500]);
        }
        Schema::create('sales_invoices', function (Blueprint $table) {
            $table->uuid('company_id');
            $table->uuid('journal_entry_id');
            $table->string('status');
        });
        DB::table('sales_invoices')->insert([
            'company_id' => $company->id, 'journal_entry_id' => $entry->id, 'status' => 'issued',
        ]);

        $response = $this->withHeaders($headers)
            ->patchJson("/api/v1/journal-entries/{$entry->getKey()}/void");

        $response->assertConflict()
            ->assertJsonPath('message', 'This journal entry is linked to an archived transaction and cannot be changed.');

        Sanctum::actingAs(User::findOrFail($company->owner_user_id), [], 'sanctum');
        $this->patchJson("/api/v1/journal-entries/{$entry->id}/void", [], ['Idempotency-Key' => 'blocked'])
            ->assertConflict();
        $this->assertDatabaseHas('sales_invoices', ['journal_entry_id' => $entry->id, 'status' => 'issued']);
        $this->assertDatabaseCount('financial_command_receipts', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'journal_entry.voided']);

        $this->assertDatabaseHas('journal_entries', [
            'id' => $entry->getKey(),
            'status' => 'posted',
        ]);
    }

    public function test_archived_cheque_and_reversal_entries_cannot_be_manually_voided(): void
    {
        [$company, $headers] = $this->actingAsJournalWriter('journal-archived-cheque');
        $fundSource = FundSource::query()->create([
            'company_id' => $company->getKey(),
            'name' => 'Archived Cheque Disbursements',
            'status' => 'active',
        ]);
        $bankAccount = Account::query()->create([
            'company_id' => $company->getKey(),
            'tenant_id' => $company->getKey(),
            'code' => '1100',
            'name' => 'Bank',
            'type' => 'asset',
            'is_posting' => true,
            'status' => 'active',
        ]);
        $bookId = (string) Str::uuid();
        DB::table('cheque_books')->insert([
            'id' => $bookId,
            'company_id' => $company->getKey(),
            'bank_account_id' => $bankAccount->getKey(),
            'name' => 'Main Book',
            'bank_name' => 'Bank',
            'start_number' => 1,
            'end_number' => 5,
            'next_number' => 2,
        ]);

        $entryIds = [];
        foreach ([1, 2] as $entryNumber) {
            $entryIds[] = JournalEntry::query()->create([
                'company_id' => $company->getKey(),
                'prefix' => 'CD',
                'entry_number' => $entryNumber,
                'entry_date' => '2046-02-10',
                'fund_source_id' => $fundSource->getKey(),
                'type' => 'general',
                'status' => 'posted',
                'amount' => 250,
            ])->getKey();
        }
        DB::table('cheque_disbursements')->insert([
            'id' => (string) Str::uuid(),
            'company_id' => $company->getKey(),
            'cheque_book_id' => $bookId,
            'bank_account_id' => $bankAccount->getKey(),
            'journal_entry_id' => $entryIds[0],
            'reversal_journal_entry_id' => $entryIds[1],
            'cheque_date' => '2046-02-10',
            'payee_name' => 'Supplier',
            'amount' => 250,
            'amount_in_words' => 'Two Hundred Fifty',
            'status' => 'voided',
        ]);

        foreach ($entryIds as $entryId) {
            $this->withHeaders($headers)
                ->patchJson("/api/v1/journal-entries/{$entryId}/void")
                ->assertConflict()
                ->assertJsonPath('message', 'This journal entry is linked to an archived transaction and cannot be changed.');

            $this->assertDatabaseHas('journal_entries', ['id' => $entryId, 'status' => 'posted']);
        }

        Sanctum::actingAs(User::findOrFail($company->owner_user_id), [], 'sanctum');
        foreach ($entryIds as $entryId) {
            $version = $this->getJson("/api/v1/journal-entries/{$entryId}")
                ->assertOk()->assertJsonPath('data.sourceLinked', true)->json('data.version');
            $this->patchJson("/api/v1/journal-entries/{$entryId}/void", [], ['X-Journal-Version' => $version])
                ->assertConflict();
        }
    }

    /**
     * @return array{0: Tenant, 1: array<string, string>}
     */
    private function actingAsJournalWriter(string $slug): array
    {
        $user = User::factory()->create([
            'company_id' => null,
        ]);

        $company = Tenant::create([
            'name' => 'Journal Void '.strtoupper($slug),
            'slug' => $slug,
            'status' => 'active',
            'timezone' => 'UTC',
            'owner_user_id' => $user->getKey(),
        ]);

        $user->forceFill(['company_id' => $company->getKey()])->save();
        $this->openPeriod($company, '2046-02-10');

        $member = User::factory()->create();
        $membership = TenantMembership::create([
            'tenant_id' => $company->id, 'user_id' => $member->id, 'status' => 'active',
            'invited_by_user_id' => $user->id, 'joined_at' => now(),
        ]);
        $role = Role::create([
            'tenant_id' => $company->id, 'key' => 'journal-writer', 'name' => 'Journal Writer',
            'status' => 'active', 'access_level' => 'write', 'module_permissions' => ['journal' => ['write']],
        ]);
        $membership->roles()->attach($role);
        Sanctum::actingAs($member, [], 'sanctum');

        return [$company, [
            'X-Company-ID' => (string) $company->getKey(),
        ]];
    }
}
