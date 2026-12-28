<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Database\Seeders\CoaAccountTypeSeeder;
use Modules\Accounting\Database\Seeders\CoaDetailTypeSeeder;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\JournalEntries\JournalItem;
use Modules\Accounting\Models\JournalEntries\JournalNumber;
use Modules\Accounting\Models\PeriodManagement\AccountingPeriod;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Accounting\Models\Taxes\Tax;
use Modules\Users\Models\Role;
use Modules\Users\Models\Tenant;
use Modules\Users\Models\TenantMembership;
use RuntimeException;
use Tests\TestCase;

class JournalEntriesApiTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/journal-entries';

    private function vatClassification(): array
    {
        $this->seed([CoaAccountTypeSeeder::class, CoaDetailTypeSeeder::class]);
        $detail = DB::table('detail_types')->where('code', 'prepayments-and-other-current-assets')->sole();

        return ['account_type_id' => $detail->account_type_id, 'detail_type_id' => $detail->id];
    }

    private function entry(): array
    {
        [$tenant, $headers] = $this->actingAsJournalOwner();
        $this->withHeaders($headers);
        $this->createOpenPeriod($tenant, '2026-02-26');
        $scope = ['company_id' => $tenant->id];
        $setup = $scope + ['status' => 'active'];
        $asset = $setup + ['tenant_id' => $tenant->id, 'type' => 'asset', 'is_posting' => true, 'is_contra' => false, 'normal_balance' => 'debit'];
        $expense = Account::factory()->create(['type' => 'expense', 'code' => '5001', 'normal_balance' => 'debit'] + $asset);
        $bank = Account::factory()->create($asset + ['code' => '1002']);
        $vat = Account::factory()->create($asset + ['code' => '3004', 'name' => 'Input VAT'] + $this->vatClassification());
        $tax = Tax::create($setup + ['name' => 'VAT', 'rate' => 10, 'journal_input_vat' => true]);
        $series = JournalNumber::create($setup + ['name' => 'Manual', 'prefix' => 'JE', 'reset_interval' => 'yearly']);
        $fund = FundSource::create($setup + ['name' => 'Operating']);
        $payload = [
            'journalNumberId' => $series->id, 'date' => '2026-02-26', 'type' => 'general',
            'fundSourceId' => $fund->id, 'status' => 'posted',
            'journalItems' => [
                ['accountId' => $expense->id, 'debit' => '100.00'],
                ['accountId' => $bank->id, 'credit' => '100.00'],
            ],
        ];

        return [$payload, $tenant, $tax, $vat];
    }

    public function test_manual_expense_without_mappings_reconciles_once_across_ledger_and_fund(): void
    {
        [$payload, $company, $tax, $vat] = $this->entry();
        $tax->update(['rate' => 12]);
        $payload['journalItems'][0]['taxId'] = $tax->id;
        $payload['journalItems'][1]['credit'] = '112.00';
        $key = ['Idempotency-Key' => 'free-expense'];
        $id = $this->postJson(self::PATH, $payload, $key)->assertCreated()->json('data.id');
        $this->postJson(self::PATH, $payload, $key)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('journal_items', 3);
        $this->assertDatabaseHas('journal_entries', ['id' => $id, 'company_id' => $company->id, 'amount' => '112.00']);
        $this->assertDatabaseHas('journal_items', ['account_id' => $vat->id, 'type' => 'debit', 'amount' => '12.00', 'is_generated_input_vat' => true]);
        $this->assertDatabaseHas('journal_items', ['account_id' => $payload['journalItems'][0]['accountId'], 'type' => 'debit', 'amount' => '100.00']);
        $this->assertDatabaseHas('journal_items', ['account_id' => $payload['journalItems'][1]['accountId'], 'type' => 'credit', 'amount' => '112.00']);
        $dates = ['startDate' => '2026-02-01', 'endDate' => '2026-02-28'];
        $ledger = collect($this->getJson('/api/v1/general-ledger/accounts?'.http_build_query($dates + [
            'accountIds' => Account::forCompany($company->id)->pluck('id')->all(),
        ]))->assertOk()->json());
        $this->assertEquals(112, $ledger->sum('debit'));
        $this->assertEquals(112, $ledger->sum('credit'));
        $this->getJson('/api/v1/fund-overview?date_from=2026-02-01&date_to=2026-02-28')->assertOk()
            ->assertJsonPath('totals.operating', '-100.00')
            ->assertJsonPath('totals.closing', '-100.00')
            ->assertJsonPath('totals.difference', '0.00');
    }

    public function test_an_expense_payment_cannot_be_disguised_as_a_closing_transfer(): void
    {
        [$payload] = $this->entry();
        $payload['type'] = 'closing';
        $before = DB::table('audit_logs')->count();
        $this->postJson(self::PATH, $payload)->assertUnprocessable()->assertJsonValidationErrors('journalItems.1.accountId');
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('journal_items', 0);
        $this->assertDatabaseCount('audit_logs', $before);
    }

    public function test_withholding_and_unclassified_rates_cannot_generate_recoverable_vat_even_at_zero_rounded_tax(): void
    {
        [$payload, $company] = $this->entry();
        foreach (['Withholding Tax', 'VAT', 'Income Tax'] as $label) {
            $rate = Tax::create(['company_id' => $company->id, 'status' => 'active', 'name' => $label, 'rate' => 8]);
            $payload['journalItems'][0]['taxId'] = $rate->id;
            foreach ([['100', '108'], ['0.01', '0.01']] as [$base, $gross]) {
                $payload['journalItems'][0]['debit'] = $base;
                $payload['journalItems'][1]['credit'] = $gross;
                $this->postJson(self::PATH, $payload)->assertUnprocessable()->assertJsonValidationErrors('journalItems.0.taxId');
            }
            $this->assertFalse((bool) $rate->refresh()->is_used);
        }
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseHas('journal_numbers', ['starting_number' => 1]);
    }

    public function test_generated_vat_requires_an_expense_debit_and_a_compatible_rate_label(): void
    {
        [$payload, , $tax] = $this->entry();
        $expense = $payload['journalItems'][0]['accountId'];
        $bank = $payload['journalItems'][1]['accountId'];
        foreach ([[$bank, 'debit', $expense, 'credit'], [$expense, 'credit', $bank, 'debit']] as [$id, $side, $other, $offset]) {
            $payload['journalItems'] = [
                ['accountId' => $id, $side => '100.00', 'taxId' => $tax->id],
                ['accountId' => $other, $offset => '110.00'],
            ];
            $this->postJson(self::PATH, $payload)->assertUnprocessable()->assertJsonValidationErrors('journalItems.0.taxId');
        }
        $payload['journalItems'] = [
            ['accountId' => $expense, 'debit' => '100.00', 'taxId' => $tax->id],
            ['accountId' => $bank, 'credit' => '110.00'],
        ];
        Account::whereKey($expense)->update(['is_contra' => true]);
        $this->postJson(self::PATH, $payload)->assertUnprocessable()->assertJsonValidationErrors('journalItems.0.taxId');
        Account::whereKey($expense)->update(['is_contra' => false]);
        $tax->update(['name' => 'Withholding tax']);
        $this->postJson(self::PATH, $payload)->assertUnprocessable()->assertJsonValidationErrors('journalItems.0.taxId');
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertFalse((bool) $tax->refresh()->is_used);
    }

    public function test_generated_input_tax_cannot_be_routed_to_a_bank_named_input_vat(): void
    {
        [$payload, $company, $tax, $vat] = $this->entry();
        $detail = $vat->detail_type_id;
        $payload['journalItems'][0]['taxId'] = $tax->id;
        $payload['journalItems'][1]['credit'] = '110.00';
        $vat->update(['detail_type_id' => DB::table('detail_types')->where('code', 'bank-accounts')->sole()->id]);
        $this->postJson(self::PATH, $payload)->assertUnprocessable()->assertJsonValidationErrors('journalItems');
        $vat->update(['detail_type_id' => null, 'account_type_id' => null]);
        $this->postJson(self::PATH, $payload)->assertUnprocessable()->assertJsonValidationErrors('journalItems');
        $vat->update(['detail_type_id' => $detail]);
        Schema::table('tenants', fn (Blueprint $table) => $table->uuid('default_accounts_receivable_account_id')->nullable());
        DB::table('tenants')->where('id', $company->id)->update(['default_accounts_receivable_account_id' => $vat->id]);
        $this->postJson(self::PATH, $payload)->assertUnprocessable()->assertJsonValidationErrors('journalItems');
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_generated_tax_requires_a_single_compatible_account_and_recognizes_the_starter_chart(): void
    {
        [$payload, , $tax, $vat] = $this->entry();
        $payload['journalItems'][0]['taxId'] = $tax->id;
        $payload['journalItems'][1]['credit'] = '110.00';
        $type = DB::table('account_types')->insertGetId(['name' => 'Current Assets', 'code' => 'current-assets', 'core_type' => 'asset', 'is_active' => true]);
        $detail = DB::table('detail_types')->insertGetId(['name' => 'Tax Assets', 'code' => 'tax-assets', 'account_type_id' => $type, 'is_active' => true]);
        $starter = $vat->replicate()->fill(['code' => '1510', 'account_type_id' => $type, 'detail_type_id' => $detail]);
        $starter->save();
        $this->postJson(self::PATH, $payload)->assertUnprocessable()->assertJsonValidationErrors('journalItems');
        $vat->update(['status' => 'inactive']);
        $this->postJson(self::PATH, $payload)->assertCreated();
        $this->assertDatabaseHas('journal_items', ['account_id' => $starter->id, 'amount' => '10.00', 'is_generated_input_vat' => true]);
    }

    public function test_browser_journal_changes_require_a_reviewed_version_even_for_replay(): void
    {
        [$payload, $company] = $this->entry();
        $payload['status'] = 'draft';
        $id = $this->postJson(self::PATH, $payload)->assertCreated()->json('data.id');
        $path = self::PATH.'/'.$id;
        $browser = [
            'X-Browser-Session' => '1', 'X-Actor-ID' => (string) $company->owner_user_id,
            'X-Company-ID' => $company->id, 'Idempotency-Key' => 'reviewed',
        ];
        foreach (['' => $payload, '/post' => [], '/void' => []] as $suffix => $data) {
            $this->patchJson($path.$suffix, $data, $browser)->assertUnprocessable()->assertJsonValidationErrors('X-Journal-Version');
        }
        $this->assertDatabaseCount('financial_command_receipts', 0);
        $this->assertDatabaseHas('journal_entries', ['id' => $id, 'status' => 'draft']);
        $reviewed = $browser + ['X-Journal-Version' => $this->getJson($path)->json('data.version')];
        $first = $this->patchJson($path.'/post', [], $reviewed)->assertOk();
        $this->patchJson($path.'/post', [], $browser)->assertUnprocessable()->assertJsonValidationErrors('X-Journal-Version');
        $this->assertSame($first->getContent(), $this->patchJson($path.'/post', [], $reviewed)->assertOk()->getContent());
        $this->assertDatabaseCount('financial_command_receipts', 1);
    }

    public function test_versioned_edits_post_and_void_recheck_current_content_and_replay_committed_commands(): void
    {
        $this->freezeTime();
        [$p] = $this->entry();
        $p['status'] = 'draft';
        $id = $this->postJson(self::PATH, $p)->assertCreated()->json('data.id');
        $path = self::PATH.'/'.$id;
        $version = $this->getJson($path.'/edit')->assertOk()->json('version');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $version);
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('data.0.version', $version)
            ->assertJsonPath('data.0.sourceLinked', false);
        $this->getJson($path)->assertOk()->assertJsonPath('data.version', $version);
        foreach (['', str_repeat('A', 64), str_repeat('a', 63), $version.', '.$version] as $invalid) {
            $this->patchJson($path.'/post', [], ['X-Journal-Version' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('X-Journal-Version');
        }
        $this->patchJson($path, $p, ['X-Journal-Version' => 'bad'])->assertUnprocessable();
        $this->patchJson($path.'/void', [], ['X-Journal-Version' => 'bad'])->assertUnprocessable();

        $p['journalItems'][0]['description'] = 'Same cents, different line';
        $first = ['X-Journal-Version' => $version, 'Idempotency-Key' => 'version-edit'];
        $saved = $this->patchJson($path, $p, $first)->assertOk();
        $next = $this->getJson($path.'/edit')->assertOk()->json('version');
        $this->assertNotSame($version, $next);
        $this->patchJson($path, $p, ['X-Journal-Version' => $next] + $first)->assertConflict();
        $this->patchJson($path, $p, ['Idempotency-Key' => 'version-edit'])->assertConflict();
        $p['note'] = 'Second edit';
        $stale = ['X-Journal-Version' => $version];
        $this->patchJson($path, $p, $stale)->assertConflict();
        $this->patchJson($path.'/post', [], $stale)->assertConflict();
        $this->patchJson($path.'/void', [], $stale)->assertConflict();
        $this->patchJson($path, $p, ['X-Journal-Version' => $next])->assertOk();
        $current = $this->getJson($path)->assertOk()->json('data.version');
        $this->assertNotSame($next, $current);
        $post = ['X-Journal-Version' => $current, 'Idempotency-Key' => 'version-post'];
        $this->patchJson($path.'/post', [], $post)->assertOk();
        $this->patchJson($path.'/void', [], ['X-Journal-Version' => $current])->assertConflict();
        $void = ['X-Journal-Version' => $this->getJson($path)->json('data.version'), 'Idempotency-Key' => 'version-void'];
        $this->patchJson($path.'/void', [], $void)->assertOk();
        $this->patchJson($path.'/void', [], $void)->assertOk();
        $this->patchJson($path.'/post', [], $post)->assertOk();
        unset($p['note']);
        $this->assertSame($saved->getContent(), $this->patchJson($path, $p, $first)->assertOk()->getContent());
        $this->assertDatabaseHas('journal_entries', ['id' => $id, 'status' => 'void', 'notes' => 'Second edit']);
        $this->assertSame(2, AuditLog::where('action', 'journal_entry.updated')->count());
        $this->assertDatabaseCount('financial_command_receipts', 3);
    }

    public function test_invalid_journal_amounts_are_searchable_and_cannot_be_edited_posted_or_voided(): void
    {
        [$p] = $this->entry();
        $p['status'] = 'draft';
        $id = $this->postJson(self::PATH, $p)->assertCreated()->json('data.id');
        $path = self::PATH.'/'.$id;
        $review = self::PATH.'?amount_review=1&status=draft';
        $this->getJson($review)->assertOk()->assertJsonPath('meta.total', 0);
        $bad = DB::getDriverName() === 'pgsql' ? ['NaN', '0', '-1.01'] : ['0', '-1.01', '1.001', 'invalid', '1e99', '1e999'];
        $entry = DB::table('journal_entries')->where('id', $id);
        $item = DB::table('journal_items')->where('journal_entry_id', $id)->where('type', 'credit');
        foreach ([$entry, $item] as $index => $target) {
            foreach ($bad as $amount) {
                $target->update(['amount' => $amount]);
                $version = $this->getJson($path)->assertOk()->assertJsonPath('data.amountReviewRequired', true)
                    ->assertJsonPath('data.amount', $index === 0 ? null : 100)->assertJsonPath('data.dateReviewRequired', false)
                    ->json('data.version');
                $row = $this->getJson($review)->assertOk()->assertJsonPath('meta.total', 1)
                    ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.amountReviewRequired', true)
                    ->assertJsonPath('data.0.version', $version)->json('data.0');
                $this->assertSame($index === 0 ? 100 : null, collect($row['journalItems'])->firstWhere('type', 'credit')['amount']);
                $this->getJson($path.'/edit')->assertUnprocessable()->assertJsonValidationErrors('amount');
                foreach ([[], ['X-Journal-Version' => $version]] as $headers) {
                    $headers['Idempotency-Key'] = 'damaged-money';
                    $this->patchJson($path.'/post', [], $headers)->assertUnprocessable()->assertJsonValidationErrors('amount');
                    $this->patchJson($path.'/void', [], $headers)->assertUnprocessable()->assertJsonValidationErrors('amount');
                    $this->patchJson($path, $p, $headers)->assertUnprocessable()->assertJsonValidationErrors('amount');
                }
                $this->assertDatabaseHas('journal_entries', ['id' => $id, 'status' => 'draft']);
            }
            $target->update(['amount' => '999999999999.99']);
            $this->getJson($path)->assertOk()->assertJsonPath('data.amountReviewRequired', false);
            $this->getJson($review)->assertOk()->assertJsonPath('meta.total', 0);
            $target->update(['amount' => '100.00']);
        }
        $this->getJson(self::PATH.'?amount_review=yes')->assertUnprocessable()->assertJsonValidationErrors('amount_review');
        $this->assertDatabaseCount('financial_command_receipts', 0);
        $this->assertSame(0, AuditLog::whereIn('action', ['journal_entry.updated', 'journal_entry.posted', 'journal_entry.voided'])->count());
    }

    public function test_invalid_journal_days_stay_visible_without_permitting_manual_writes(): void
    {
        [$p] = $this->entry();
        $invalid = DB::getDriverName() === 'pgsql' ? '-infinity' : '2026-02-30';
        foreach (['draft', 'posted'] as $status) {
            $p['status'] = $status;
            $id = $this->postJson(self::PATH, $p)->assertCreated()->json('data.id');
            $path = self::PATH.'/'.$id;
            $this->getJson($path)->assertOk()->assertJsonPath('data.date', $p['date']);
            $review = self::PATH.'?date_review=1&status='.$status;
            $this->getJson($review)->assertOk()->assertJsonPath('meta.total', 0);
            DB::table('journal_entries')->where('id', $id)->update(['entry_date' => $invalid]);
            $version = $this->getJson($path)->assertOk()->assertJsonPath('data.date', null)
                ->assertJsonPath('data.dateReviewRequired', true)->assertDontSee($invalid)->json('data.version');
            $this->getJson(self::PATH.'?status='.$status)->assertOk()->assertJsonPath('data.0.date', null)
                ->assertJsonPath('data.0.dateReviewRequired', true);
            $this->getJson($review)->assertOk()->assertJsonPath('meta.total', 1)
                ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.dateReviewRequired', true);
            $this->getJson($path.'/edit')->assertUnprocessable()->assertJsonValidationErrors('date');
            foreach ([[], ['X-Journal-Version' => $version]] as $headers) {
                $headers['Idempotency-Key'] = 'invalid-day-'.$status;
                $this->patchJson($path.'/void', [], $headers)->assertUnprocessable()->assertJsonValidationErrors('date');
                if ($status === 'draft') {
                    $this->patchJson($path.'/post', [], $headers)->assertUnprocessable()->assertJsonValidationErrors('date');
                    $this->patchJson($path, $p, $headers)->assertUnprocessable()->assertJsonValidationErrors('date');
                }
            }
            $this->assertDatabaseHas('journal_entries', ['id' => $id, 'entry_date' => $invalid, 'status' => $status]);
        }
        $this->getJson(self::PATH.'?date_review=yes')->assertUnprocessable()->assertJsonValidationErrors('date_review');
        $this->assertDatabaseCount('financial_command_receipts', 0);
        $this->assertSame(0, AuditLog::whereIn('action', ['journal_entry.updated', 'journal_entry.posted', 'journal_entry.voided'])->count());
    }

    public function test_version_ignores_clocks_but_includes_raw_header_and_generated_vat_lines(): void
    {
        [$p, , $tax] = $this->entry();
        $p['status'] = 'draft';
        $p['journalItems'][0]['taxId'] = $tax->id;
        $p['journalItems'][1]['credit'] = '110.00';
        $id = $this->postJson(self::PATH, $p)->assertCreated()->json('data.id');
        $path = self::PATH.'/'.$id;
        $version = $this->getJson($path.'/edit')->assertOk()->assertJsonCount(2, 'journalItems')->json('version');
        DB::table('journal_entries')->where('id', $id)->update(['updated_at' => now()->addDay()]);
        $vat = DB::table('journal_items')->where('journal_entry_id', $id)->where('is_generated_input_vat', true);
        $vat->update(['updated_at' => now()->addDay()]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.version', $version);
        $vat->update(['description' => 'Changed VAT detail']);
        $this->patchJson($path.'/post', [], ['X-Journal-Version' => $version])->assertConflict();
        $next = $this->getJson($path.'/edit')->assertOk()->json('version');
        $this->assertNotSame($version, $next);
        DB::table('journal_entries')->where('id', $id)->update(['notes' => 'Changed header']);
        $this->patchJson($path, $p, ['X-Journal-Version' => $next])->assertConflict();
        $this->assertDatabaseHas('journal_entries', ['id' => $id, 'notes' => 'Changed header', 'status' => 'draft']);
    }

    public function test_register_sorts_and_searches_full_journal_numbers_including_zero(): void
    {
        [$p] = $this->entry();
        foreach ([[10001, 1, 'B', 'posted'], [2222, 3, 'A', 'draft'], [9999, 2, 'C', 'void']] as [$number, $amount, $ref, $status]) {
            JournalEntry::create([
                'company_id' => FundSource::sole()->company_id, 'fund_source_id' => $p['fundSourceId'],
                'prefix' => 'JE', 'entry_number' => $number, 'entry_date' => $p['date'], 'type' => 'general',
                'amount' => $amount, 'reference_number' => $ref, 'status' => $status,
            ]);
        }
        foreach (['0', 'JE-10001', 'je10001'] as $search) {
            $this->getJson(self::PATH.'?search='.$search)->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.journalNumber', 10001);
        }
        foreach ([
            'journalNumber' => [2222, 9999, 10001], 'amount' => [10001, 9999, 2222],
            'referenceNumber' => [2222, 10001, 9999], 'status' => [2222, 10001, 9999],
        ] as $sort => $expected) {
            $rows = $this->getJson(self::PATH."?sort=$sort&order=asc")->assertOk()->json('data');
            $this->assertSame($expected, array_column($rows, 'journalNumber'));
        }
        $this->getJson(self::PATH.'?sort=notes')->assertUnprocessable();
    }

    public function test_source_links_are_batched_per_page_and_block_manual_commands_even_after_preflight(): void
    {
        [$p, $tenant] = $this->entry();
        $p['status'] = 'draft';
        $ids = [];
        foreach (range(0, 6) as $i) {
            $ids[] = $this->postJson(self::PATH, $p)->assertCreated()->json('data.id');
        }
        $path = self::PATH.'/'.$ids[0];
        $version = $this->getJson($path)->assertOk()->assertJsonPath('data.sourceLinked', false)->json('data.version');
        $headers = ['X-Journal-Version' => $version];
        $company = ['company_id' => $tenant->id];
        // Simulate archived company data in Free. An old payment schema
        // can predate reversal links.
        Schema::create('sales_invoices', function (Blueprint $table) {
            $table->uuid('company_id');
            $table->uuid('journal_entry_id');
            $table->uuid('reversal_journal_entry_id')->nullable();
            $table->string('status');
        });
        Schema::create('sales_invoice_payments', function (Blueprint $table) {
            $table->uuid('company_id');
            $table->uuid('journal_entry_id');
        });
        Schema::create('expenses', function (Blueprint $table) {
            $table->uuid('company_id');
            $table->uuid('journal_entry_id');
            $table->uuid('payment_journal_entry_id');
        });
        DB::table('sales_invoices')->insert($company + [
            'status' => 'issued', 'journal_entry_id' => $ids[0], 'reversal_journal_entry_id' => $ids[1],
        ]);
        DB::table('sales_invoice_payments')->insert([
            $company + ['journal_entry_id' => $ids[2]],
            $company + ['journal_entry_id' => $ids[3]],
        ]);
        DB::table('expenses')->insert($company + [
            'journal_entry_id' => $ids[4], 'payment_journal_entry_id' => $ids[5],
        ]);

        $this->getJson($path)->assertOk()->assertJsonPath('data.sourceLinked', true)->assertJsonPath('data.version', $version);
        $this->patchJson($path, $p, $headers)->assertConflict();
        $this->patchJson($path.'/post', [], $headers)->assertConflict();
        $this->patchJson($path.'/void', [], $headers)->assertConflict();
        // Integration clients can omit a version, but that cannot turn a
        // document posting into an independently editable manual draft.
        $this->patchJson($path, $p)->assertConflict();
        $this->patchJson($path.'/post')->assertConflict();
        $this->patchJson(self::PATH.'/'.$ids[5].'/void', [], ['Idempotency-Key' => 'blocked-void'])->assertConflict();
        $this->assertDatabaseHas('sales_invoices', ['journal_entry_id' => $ids[0], 'status' => 'issued']);
        $this->assertDatabaseHas('journal_entries', ['id' => $ids[0], 'status' => 'draft']);
        $this->assertDatabaseCount('financial_command_receipts', 0);
        $this->assertSame(0, AuditLog::whereIn('action', ['journal_entry.updated', 'journal_entry.posted', 'journal_entry.voided'])->count());

        $counts = [];
        DB::enableQueryLog();
        try {
            foreach ([5, 20] as $size) {
                DB::flushQueryLog();
                $rows = $this->getJson(self::PATH."?sort=journalNumber&order=asc&per_page=$size")->assertOk()->json('data');
                $queries = collect(DB::getQueryLog());
                $counts[$size] = $queries->count();
                $sources = $queries->filter(fn ($q) => str_contains($q['query'], 'from "sales_invoices"'));
                $this->assertCount(1, $sources);
                $this->assertSame(array_slice($ids, 0, $size), array_column($rows, 'id'));
                foreach ($rows as $index => $row) {
                    $this->assertSame($index !== 6, $row['sourceLinked'], "Entry index $index");
                }
                if ($size === 5) {
                    $this->assertNotContains($ids[5], $sources->first()['bindings']);
                }
            }
            $this->assertSame($counts[5], $counts[20]);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        // A malformed reference from another company must not mark our manual journal.
        $owner = User::factory()->create();
        $other = Tenant::create([
            'name' => 'Other', 'slug' => 'other-journal-owner', 'owner_user_id' => $owner->id,
            'status' => 'active', 'timezone' => 'UTC',
        ]);
        DB::table('sales_invoices')->insert([
            'company_id' => $other->id, 'status' => 'issued', 'journal_entry_id' => $ids[6],
        ]);
        $this->getJson(self::PATH.'/'.$ids[6])->assertOk()->assertJsonPath('data.sourceLinked', false);
        $this->patchJson(self::PATH.'/'.$ids[6].'/post')->assertConflict()->assertDontSee($other->id);
        $this->assertDatabaseHas('journal_entries', ['id' => $ids[6], 'status' => 'draft']);
    }

    public function test_an_unscoped_archived_reference_prevents_void_without_exposing_its_source(): void
    {
        [$payload] = $this->entry();
        $id = $this->postJson(self::PATH, $payload)->assertCreated()->json('data.id');
        Schema::create('purchase_receipts', fn (Blueprint $table) => $table->uuid('journal_entry_id'));
        DB::table('purchase_receipts')->insert(['journal_entry_id' => $id]);
        $this->getJson(self::PATH.'/'.$id)->assertOk()->assertJsonPath('data.sourceLinked', false);
        $this->patchJson(self::PATH.'/'.$id.'/void')->assertConflict()->assertDontSee('purchase_receipts');
        $this->assertDatabaseHas('journal_entries', ['id' => $id, 'status' => 'posted']);
    }

    public function test_unknown_vat_provenance_remains_distinct_from_generated_and_manual_lines(): void
    {
        [$payload, , $tax, $vat] = $this->entry();
        $payload['journalItems'][0]['taxId'] = $tax->id;
        $payload['journalItems'][1]['credit'] = '110.00';
        $id = $this->postJson(self::PATH, $payload)->assertCreated()->json('data.id');
        $expense = $payload['journalItems'][0]['accountId'];
        DB::table('journal_items')->where('account_id', $expense)->update(['is_generated_input_vat' => null]);
        $rows = collect($this->getJson(self::PATH.'/'.$id)->assertOk()->json('data.journalItems'))->keyBy('accountCode');
        $this->assertNull($rows['5001']['isGeneratedInputVat']);
        $this->assertFalse($rows['1002']['isGeneratedInputVat']);
        $this->assertTrue($rows[$vat->code]['isGeneratedInputVat']);
    }

    public function test_dual_sided_and_empty_lines_do_not_survive_a_balanced_total(): void
    {
        [$p] = $this->entry();
        $a = $p['journalItems'][0]['accountId'];
        $b = $p['journalItems'][1]['accountId'];
        foreach ([
            [[100, 50], [0, 50]],
            [[100, -10], [0, 110]],
            [[100, 0], [0, 100], [0, 0]],
            [[100, 0], [0, 100], [null, null]],
            [['0.001', 0], [0, '0.001']],
            [['999999999999.99', 0], [1, 0], [0, '999999999999.99'], [0, 1]],
        ] as $lines) {
            $p['journalItems'] = array_map(fn ($sides) => [
                'accountId' => $sides[0] ? $a : $b, 'debit' => $sides[0], 'credit' => $sides[1],
            ], $lines);
            $this->postJson(self::PATH, $p)->assertUnprocessable();
        }
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseHas('journal_numbers', ['starting_number' => 1]);
    }

    public function test_tax_draft_round_trip_keeps_manual_vat_and_rounds_each_line_once(): void
    {
        [$p, , $tax, $vat] = $this->entry();
        $p['status'] = 'draft';
        $taxed = ['accountId' => $p['journalItems'][0]['accountId'], 'taxId' => $tax->id, 'debit' => '0.05'];
        $p['journalItems'] = [
            $taxed, $taxed,
            ['accountId' => $vat->id, 'description' => 'Other input tax', 'debit' => '1.00'],
            ['accountId' => $p['journalItems'][1]['accountId'], 'credit' => '1.12'],
        ];
        $id = $this->postJson(self::PATH, $p)->assertCreated()->json('data.id');
        $path = self::PATH.'/'.$id;
        $this->assertDatabaseCount('journal_items', 5);
        $draft = $this->getJson($path.'/edit')->assertOk()->assertJsonCount(4, 'journalItems')->json();
        $this->getJson($path)->assertOk()->assertJsonCount(5, 'data.journalItems')->assertJsonPath('data.status', 'draft');
        $draft['note'] = 'Reviewed';
        $this->patchJson($path, $draft)->assertOk();
        $this->assertDatabaseCount('journal_items', 5);
        $this->patchJson($path.'/post')->assertOk();
        $this->patchJson($path.'/post')->assertOk();
        $this->assertDatabaseHas('journal_entries', ['id' => $id, 'amount' => '1.12', 'status' => 'posted', 'notes' => 'Reviewed']);
        $this->assertDatabaseHas('journal_items', ['journal_entry_id' => $id, 'account_id' => $vat->id, 'amount' => '0.02']);
        $this->assertDatabaseHas('journal_items', ['journal_entry_id' => $id, 'account_id' => $vat->id, 'amount' => '1.00']);
        $view = $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.amount', 1.12)->assertJsonCount(5, 'data.journalItems')->json('data');
        $this->assertSame($view, $this->getJson(self::PATH)->assertOk()->json('data.0'));
        $this->assertSame(0.02, collect($view['journalItems'])->where('isGeneratedInputVat', true)->sole()['amount']);
        $this->getJson(self::PATH.'/invalid-id')->assertNotFound();
        $this->actingAsJournalOwner();
        $this->flushHeaders();
        $this->getJson($path)->assertNotFound();
        $this->assertSame(1, AuditLog::where('action', 'journal_entry.posted')->count());
        $this->assertSame(2, JournalNumber::first()->starting_number);
    }

    public function test_only_valid_and_current_company_setup_can_create_or_post_a_draft(): void
    {
        [$p, , $tax, $vat] = $this->entry();
        $p['journalItems'][0]['taxId'] = $tax->id;
        $p['journalItems'][1]['credit'] = '110';
        $p['status'] = 'draft';
        $id = $this->postJson(self::PATH, $p)->assertCreated()->json('data.id');
        $path = self::PATH.'/'.$id;
        foreach ([
            ['journal_numbers', $p['journalNumberId'], 'status', 'inactive'],
            ['journal_numbers', $p['journalNumberId'], 'document_type', 'sales_invoice'],
            ['fund_sources', $p['fundSourceId'], 'status', 'inactive'],
            ['accounts', $p['journalItems'][0]['accountId'], 'is_posting', false],
            ['accounts', $p['journalItems'][1]['accountId'], 'status', 'inactive'],
            ['accounts', $vat->id, 'status', 'inactive'],
            ['taxes', $tax->id, 'status', 'inactive'],
            ['taxes', $tax->id, 'rate', 15],
            ['accounting_periods', AccountingPeriod::first()->id, 'status', 'closed'],
        ] as [$table, $key, $field, $value]) {
            $row = DB::table($table)->where('id', $key);
            $before = $row->value($field);
            $row->update([$field => $value]);
            $this->postJson(self::PATH, $p)->assertUnprocessable();
            $this->patchJson($path, $p)->assertUnprocessable();
            $this->patchJson($path.'/post')->assertUnprocessable();
            $this->assertDatabaseHas('journal_entries', ['id' => $id, 'status' => 'draft']);
            $row->update([$field => $before]);
        }
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertSame(2, JournalNumber::first()->starting_number);
    }

    public function test_creating_a_posted_entry_also_requires_a_posting_ability(): void
    {
        [$p, $company] = $this->entry();
        foreach ([[], ['journal' => ['write']], ['accounting' => ['write']]] as $i => $extra) {
            $member = User::factory()->create(['company_id' => $company->id]);
            $membership = TenantMembership::create([
                'tenant_id' => $company->id, 'user_id' => $member->id, 'status' => 'active',
                'invited_by_user_id' => $company->owner_user_id, 'joined_at' => now(),
            ]);
            $role = Role::create([
                'tenant_id' => $company->id, 'key' => "clerk-$i", 'name' => "Clerk $i",
                'status' => 'active', 'access_level' => 'read', 'permission_scope' => 'global',
                'module_permissions' => array_merge_recursive(['journal' => ['read', 'create']], $extra),
            ]);
            $membership->roles()->attach($role);
            Sanctum::actingAs($member, [], 'sanctum');
            $this->postJson(self::PATH, $p)->assertStatus($i === 0 ? 403 : 201);
            $this->postJson(self::PATH, ['status' => 'draft'] + $p)->assertCreated();
        }
    }

    public function test_journal_command_replays_do_not_repeat_audits_or_allocate_another_number(): void
    {
        [$p] = $this->entry();
        $p['status'] = 'draft';
        $key = ['Idempotency-Key' => 'manual-create'];
        $first = $this->postJson(self::PATH, $p, $key)->assertCreated();
        $p['journalItems'][0]['debit'] = 100;
        $p['journalItems'][0]['credit'] = '0';
        $this->assertSame($first->getContent(), $this->postJson(self::PATH, $p, $key)->assertCreated()->getContent());
        $this->postJson(self::PATH, ['status' => 'posted'] + $p, $key)->assertConflict();
        $path = self::PATH.'/'.$first->json('data.id');
        $edit = ['Idempotency-Key' => 'manual-edit'];
        $post = ['Idempotency-Key' => 'manual-post'];
        $void = ['Idempotency-Key' => 'manual-void'];
        $changed = ['note' => 'Updated draft'] + $p;
        $this->patchJson($path, $changed, $edit)->assertOk();
        $this->patchJson($path, $p, $edit)->assertConflict();
        $this->patchJson($path.'/post', [], $edit)->assertConflict();
        $this->patchJson($path.'/post', [], $post)->assertOk();
        $this->patchJson($path.'/void', [], $post)->assertConflict();
        $this->patchJson($path.'/void', [], $void)->assertOk();
        $this->patchJson($path.'/post', [], $post)->assertOk();
        $this->patchJson($path, $changed, $edit)->assertOk();
        $this->patchJson($path.'/void', [], $void)->assertOk();
        $this->assertDatabaseCount('financial_command_receipts', 4);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('journal_items', 2);
        $this->assertSame('void', JournalEntry::sole()->status);
        $this->assertSame(2, JournalNumber::sole()->starting_number);
        foreach (['created', 'updated', 'posted', 'voided'] as $event) {
            $this->assertSame(1, AuditLog::where('action', "journal_entry.$event")->count());
        }
    }

    public function test_audit_failure_rolls_back_items_setup_flags_and_numbering(): void
    {
        [$p, , $tax] = $this->entry();
        $p['journalItems'][0]['taxId'] = $tax->id;
        $p['journalItems'][1]['credit'] = '110.00';
        AuditLog::creating(static function (AuditLog $audit) {
            if ($audit->action === 'journal_entry.created') {
                throw new RuntimeException('Synthetic failure');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->postJson(self::PATH, $p, ['Idempotency-Key' => 'manual-rollback']);
            $this->fail('An audit failure must abort posting.');
        } catch (RuntimeException $e) {
            $this->assertSame('Synthetic failure', $e->getMessage());
        }
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('journal_items', 0);
        $this->assertDatabaseHas('journal_numbers', ['starting_number' => 1, 'is_used' => false]);
        $this->assertDatabaseHas('fund_sources', ['is_used' => false]);
        $this->assertDatabaseHas('taxes', ['id' => $tax->id, 'is_used' => false]);
        $this->assertDatabaseCount('financial_command_receipts', 0);
    }

    public function test_posted_and_void_journals_retain_the_original_lines_fund_and_audit(): void
    {
        [$payload, $company] = $this->entry();
        $id = $this->postJson(self::PATH, $payload)->assertCreated()->json('data.id');
        $path = self::PATH.'/'.$id;
        $lines = JournalItem::where('journal_entry_id', $id)->orderBy('id')->get()->toArray();
        $alternate = FundSource::create(['company_id' => $company->id, 'name' => 'Alternate', 'status' => 'active']);
        $rewrite = ['status' => 'draft', 'fundSourceId' => $alternate->id, 'note' => 'Changed'] + $payload;
        foreach (['posted', 'void'] as $state) {
            $version = $this->getJson($path)->assertOk()->assertJsonPath('data.status', $state)->json('data.version');
            $this->patchJson($path, $rewrite, ['X-Journal-Version' => $version, 'Idempotency-Key' => "rewrite-$state"])
                ->assertConflict();
            $this->assertDatabaseHas('journal_entries', [
                'id' => $id, 'status' => $state, 'fund_source_id' => $payload['fundSourceId'], 'notes' => null,
            ]);
            $this->assertSame($lines, JournalItem::where('journal_entry_id', $id)->orderBy('id')->get()->toArray());
            if ($state === 'posted') {
                $this->patchJson($path.'/void', [], ['X-Journal-Version' => $version])->assertOk();
            }
        }
        $this->patchJson($path.'/post')->assertConflict();
        $this->assertDatabaseHas('fund_sources', ['id' => $alternate->id, 'is_used' => false]);
        $this->assertDatabaseCount('financial_command_receipts', 0);
        $this->assertSame(['journal_entry.created', 'journal_entry.voided'], AuditLog::where('auditable_id', $id)
            ->where('tenant_id', $company->id)->orderBy('id')->pluck('action')->all());
    }

    public function test_legacy_tax_usage_versions_the_rate_even_without_the_usage_flag(): void
    {
        [$payload, $company, $tax] = $this->entry();
        $payload['journalItems'][0]['taxId'] = $tax->id;
        $payload['journalItems'][1]['credit'] = '110.00';
        $id = $this->postJson(self::PATH, $payload)->assertCreated()->json('data.id');
        $tax->forceFill(['is_used' => false])->save();
        $this->patchJson("/api/v1/taxes/{$tax->id}", [
            'name' => 'VAT', 'rate' => '12.00', 'status' => 'active', 'journalInputVat' => true,
        ])->assertCreated();
        $this->assertSoftDeleted($tax);
        $this->assertDatabaseHas('taxes', ['id' => $tax->id, 'rate' => '10.00']);
        $this->assertDatabaseHas('journal_items', ['journal_entry_id' => $id, 'tax_id' => $tax->id, 'amount' => '100.00']);
        $this->assertNotSame($tax->id, Tax::sole()->id);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $company->id, 'action' => 'tax.versioned']);
        $lines = $this->getJson(self::PATH.'/'.$id)->assertOk()->json('data.journalItems');
        $this->assertSame(10, collect($lines)->where('taxName', 'VAT')->sole()['taxRate']);
    }

    public function test_a_stale_series_counter_never_renumbers_or_duplicates_existing_history(): void
    {
        [$p] = $this->entry();
        $this->postJson(self::PATH, $p)->assertCreated();
        DB::table('journal_numbers')->update(['starting_number' => 1]);
        $this->postJson(self::PATH, $p)->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_series_changes_have_a_company_audit_and_a_failed_audit_cannot_rename_the_prefix(): void
    {
        [$company, $headers] = $this->actingAsJournalOwner();
        $path = '/api/v1/journal-numbers';
        $data = ['name' => 'General', 'prefix' => 'GJ', 'status' => 'active', 'resetInterval' => 'yearly'];
        $this->withHeaders($headers)->postJson($path, $data)->assertCreated();
        $series = JournalNumber::sole();
        $this->patchJson("$path/{$series->id}", ['name' => 'General journal'] + $data)->assertOk();
        AuditLog::creating(static function (AuditLog $audit) {
            if ($audit->action === 'journal_number.updated') {
                throw new RuntimeException('Synthetic failure');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->patchJson("$path/{$series->id}", ['prefix' => 'XX'] + $data);
            $this->fail('Series edits must not commit without an audit.');
        } catch (RuntimeException $e) {
            $this->assertSame('Synthetic failure', $e->getMessage());
        }
        $this->assertDatabaseHas('journal_numbers', [
            'id' => $series->id, 'prefix' => 'GJ', 'starting_number' => 1, 'name' => 'General journal',
        ]);
        $this->deleteJson("$path/{$series->id}")->assertOk();
        $this->assertSame(['journal_number.created', 'journal_number.updated', 'journal_number.deleted'],
            AuditLog::where('tenant_id', $company->id)->where('auditable_id', $series->id)->orderBy('id')->pluck('action')->all());
    }

    public function test_case_variants_cannot_bypass_the_duplicate_number_check_or_split_a_series(): void
    {
        [$p, $company] = $this->entry();
        $this->postJson(self::PATH, $p)->assertCreated();
        DB::table('journal_entries')->update(['prefix' => 'je']);
        DB::table('journal_numbers')->update(['starting_number' => 1]);
        $this->postJson(self::PATH, $p)->assertUnprocessable()->assertJsonValidationErrors('journalNumberId');
        DB::table('journal_numbers')->update(['starting_number' => 2]);
        JournalNumber::create([
            'company_id' => $company->id, 'name' => 'Legacy', 'prefix' => 'Je',
            'status' => 'active', 'reset_interval' => 'daily',
        ]);
        $this->postJson(self::PATH, $p)->assertUnprocessable()->assertJsonValidationErrors('journalNumberId');
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_can_create_journal_entry_with_balanced_items(): void
    {
        [$tenant, $headers] = $this->actingAsJournalOwner();
        $this->createOpenPeriod($tenant, '2026-02-26');

        $debitAccount = Account::factory()->create([
            'company_id' => $tenant->getKey(),
            'tenant_id' => $tenant->getKey(),
            'normal_balance' => 'debit',
            'type' => 'asset',
            'is_posting' => true,
            'status' => 'active',
        ]);

        $creditAccount = Account::factory()->create([
            'company_id' => $tenant->getKey(),
            'tenant_id' => $tenant->getKey(),
            'normal_balance' => 'credit',
            'type' => 'liability',
            'is_posting' => true,
            'status' => 'active',
        ]);

        $payload = [
            'journalNumberId' => JournalNumber::query()->create([
                'company_id' => $tenant->getKey(),
                'name' => 'General Journal',
                'prefix' => 'JE',
                'starting_number' => 1,
                'status' => 'active',
                'reset_interval' => 'monthly',
            ])->getKey(),
            'date' => '2026-02-26',
            'type' => 'general',
            'fundSourceId' => FundSource::query()->create([
                'company_id' => $tenant->getKey(),
                'name' => 'General Fund',
                'status' => 'active',
            ])->getKey(),
            'referenceNumber' => 'REF-1001',
            'note' => 'Created from API test',
            'status' => 'posted',
            'journalItems' => [
                [
                    'accountId' => $debitAccount->id,
                    'description' => 'Debit row',
                    'debit' => 1000,
                    'credit' => 0,
                ],
                [
                    'accountId' => $creditAccount->id,
                    'description' => 'Credit row',
                    'debit' => 0,
                    'credit' => 1000,
                ],
            ],
        ];

        $response = $this->withHeaders($headers)->postJson('/api/v1/journal-entries', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('message', 'Journal Entry #JE-1 created');

        $this->assertDatabaseHas('journal_entries', [
            'company_id' => $tenant->getKey(),
            'entry_number' => 1,
            'entry_date' => '2026-02-26',
            'type' => 'general',
            'status' => 'posted',
            'notes' => 'Created from API test',
        ]);

        $this->assertDatabaseCount('journal_items', 2);
    }

    public function test_taxed_journal_entry_posts_input_vat_to_general_ledger(): void
    {
        [$tenant, $headers] = $this->actingAsJournalOwner();
        $this->createOpenPeriod($tenant, '2026-02-26');

        $journalNumber = JournalNumber::query()->create([
            'company_id' => $tenant->getKey(),
            'name' => 'General Journal',
            'prefix' => 'JE',
            'starting_number' => 1,
            'status' => 'active',
            'reset_interval' => 'monthly',
        ]);

        $fundSource = FundSource::query()->create([
            'company_id' => $tenant->getKey(),
            'name' => 'General Fund',
            'status' => 'active',
        ]);

        $expenseAccount = Account::factory()->create([
            'company_id' => $tenant->getKey(),
            'tenant_id' => $tenant->getKey(),
            'code' => '5209',
            'name' => 'Office Rent',
            'normal_balance' => 'debit',
            'type' => 'expense',
            'is_contra' => false,
            'is_posting' => true,
            'status' => 'active',
        ]);

        $inputVatAccount = Account::factory()->create([
            'company_id' => $tenant->getKey(),
            'tenant_id' => $tenant->getKey(),
            'code' => '3004',
            'name' => 'Input Vat',
            ...$this->vatClassification(),
            'normal_balance' => 'debit',
            'type' => 'asset',
            'is_contra' => false,
            'is_posting' => true,
            'status' => 'active',
        ]);

        $cashAccount = Account::factory()->create([
            'company_id' => $tenant->getKey(),
            'tenant_id' => $tenant->getKey(),
            'code' => '1110',
            'name' => 'Cash',
            'normal_balance' => 'debit',
            'type' => 'asset',
            'is_posting' => true,
            'status' => 'active',
        ]);

        $vat = Tax::query()->create([
            'company_id' => $tenant->getKey(),
            'name' => 'VAT',
            'rate' => 12,
            'journal_input_vat' => true,
            'status' => 'active',
        ]);

        $payload = [
            'journalNumberId' => $journalNumber->getKey(),
            'date' => '2026-02-26',
            'type' => 'general',
            'fundSourceId' => $fundSource->getKey(),
            'referenceNumber' => 'VAT-INPUT-001',
            'note' => 'Purchase with input VAT',
            'status' => 'posted',
            'journalItems' => [
                [
                    'accountId' => $expenseAccount->getKey(),
                    'taxId' => $vat->getKey(),
                    'description' => 'Rent exclusive of VAT',
                    'debit' => 100,
                    'credit' => 0,
                ],
                [
                    'accountId' => $cashAccount->getKey(),
                    'description' => 'Cash paid',
                    'debit' => 0,
                    'credit' => 112,
                ],
            ],
        ];

        $response = $this->withHeaders($headers)->postJson('/api/v1/journal-entries', $payload);

        $response->assertCreated();

        $entryId = $response->json('data.id');

        $this->assertDatabaseHas('journal_items', [
            'journal_entry_id' => $entryId,
            'account_id' => $expenseAccount->getKey(),
            'type' => 'debit',
            'amount' => 100,
        ]);
        $this->assertDatabaseHas('journal_items', [
            'journal_entry_id' => $entryId,
            'account_id' => $inputVatAccount->getKey(),
            'description' => 'Input VAT - VAT',
            'type' => 'debit',
            'amount' => 12,
        ]);
        $this->assertDatabaseHas('journal_items', [
            'journal_entry_id' => $entryId,
            'account_id' => $cashAccount->getKey(),
            'type' => 'credit',
            'amount' => 112,
        ]);

        $this->withHeaders($headers)
            ->getJson(sprintf(
                '/api/v1/general-ledger/accounts?startDate=2026-02-01&endDate=2026-02-28&accountIds[]=%s',
                $inputVatAccount->getKey()
            ))
            ->assertOk()
            ->assertJsonPath('0.id', (string) $inputVatAccount->getKey())
            ->assertJsonPath('0.debit', 12)
            ->assertJsonPath('0.balance', 12)
            ->assertJsonPath('0.transactions.0.description', 'Input VAT - VAT');
    }

    public function test_can_list_journal_entries_with_search(): void
    {
        [$tenant, $headers] = $this->actingAsJournalOwner();

        $debitAccount = Account::factory()->create([
            'company_id' => $tenant->getKey(),
            'tenant_id' => $tenant->getKey(),
            'normal_balance' => 'debit',
            'type' => 'asset',
            'is_posting' => true,
            'status' => 'active',
        ]);

        $creditAccount = Account::factory()->create([
            'company_id' => $tenant->getKey(),
            'tenant_id' => $tenant->getKey(),
            'normal_balance' => 'credit',
            'type' => 'liability',
            'is_posting' => true,
            'status' => 'active',
        ]);

        $fundSource = FundSource::query()->create([
            'company_id' => $tenant->getKey(),
            'name' => 'General Fund',
            'status' => 'active',
        ]);

        $entry = JournalEntry::query()->create([
            'company_id' => $tenant->getKey(),
            'prefix' => 'JE',
            'entry_date' => '2026-02-15',
            'entry_number' => 1,
            'fund_source_id' => $fundSource->getKey(),
            'reference_number' => 'REF-SEARCH',
            'type' => 'general',
            'status' => 'draft',
            'notes' => 'Searchable note',
            'amount' => 500.00,
        ]);

        JournalItem::query()->create([
            'id' => (string) Str::uuid(),
            'journal_entry_id' => $entry->getKey(),
            'account_id' => $debitAccount->getKey(),
            'description' => 'Debit line',
            'type' => 'debit',
            'amount' => 500,
        ]);
        JournalItem::query()->create([
            'id' => (string) Str::uuid(),
            'journal_entry_id' => $entry->getKey(),
            'account_id' => $creditAccount->getKey(),
            'description' => 'Credit line',
            'type' => 'credit',
            'amount' => 500,
        ]);

        $response = $this->withHeaders($headers)->getJson('/api/v1/journal-entries?search=SEARCH&per_page=5');

        $response->assertOk()
            ->assertJsonPath('data.0.prefix', 'JE')
            ->assertJsonPath('data.0.journalNumber', 1)
            ->assertJsonPath('data.0.referenceNumber', 'REF-SEARCH')
            ->assertJsonPath('data.0.note', 'Searchable note')
            ->assertJsonPath('meta.total', 1);
    }

    /**
     * @return array{0: Tenant, 1: array<string, string>}
     */
    private function actingAsJournalOwner(): array
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user, [], 'sanctum');

        $tenant = Tenant::create([
            'name' => 'Journal Test '.$user->id,
            'slug' => 'journal-test-'.$user->id,
            'status' => 'active',
            'timezone' => 'UTC',
            'owner_user_id' => $user->getKey(),
        ]);

        $user->forceFill(['company_id' => $tenant->getKey()])->save();

        return [
            $tenant,
            [
                'X-Tenant-ID' => (string) $tenant->getKey(),
            ],
        ];
    }

    private function createOpenPeriod(Tenant $tenant, string $entryDate): void
    {
        $fiscalYear = FiscalYear::query()->create([
            'tenant_id' => $tenant->getKey(),
            'company_id' => $tenant->getKey(),
            'code' => 'FY-'.str_replace('-', '', $entryDate),
            'name' => 'Journal Test Fiscal Year',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
            'is_current' => true,
        ]);

        AccountingPeriod::query()->create([
            'tenant_id' => $tenant->getKey(),
            'company_id' => $tenant->getKey(),
            'fiscal_year_id' => $fiscalYear->getKey(),
            'period_number' => 2,
            'name' => 'Feb 2026',
            'start_date' => '2026-02-01',
            'end_date' => '2026-02-28',
            'status' => 'open',
            'lock_ap' => false,
            'lock_ar' => false,
            'lock_inventory' => false,
        ]);
    }
}
