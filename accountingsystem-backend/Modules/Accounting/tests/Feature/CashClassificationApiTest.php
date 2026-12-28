<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\JournalEntries\JournalItem;
use Modules\Users\Models\Company;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CashClassificationApiTest extends TestCase
{
    use RefreshDatabase;

    public static function edits(): array
    {
        return [
            'leaf gains cash name' => ['leaf', 'ordinary', 'Petty Cash', false, 0],
            'leaf loses cash name' => ['leaf', 'leaf', 'Till', false, 100],
            'ancestor gains cash name' => ['group', 'ordinary', 'Cash on Hand', false, 0],
            'ancestor loses cash name' => ['group', 'group', 'Vault', false, 100],
            'move group into cash' => ['group', 'ordinary', 'move in', false, 0],
            'move group out of cash' => ['group', 'root', 'move out', false, 100],
            'group gains cash detail' => ['group', 'ordinary', 'detail', false, 0],
            'ordinary rename' => ['leaf', 'ordinary', 'petty cash', true, 0],
            'cash alias' => ['leaf', 'leaf', 'Bank Accounts', true, 100],
            'inherited cash survives rename' => ['leaf', 'root', 'Petty Cash', true, 100],
            'detail code survives rename' => ['leaf', 'code', 'Till', true, 100],
            'detail name survives ancestor rename' => ['group', 'detail name', 'Vault', true, 100],
            'receivable keeps its role after bank rename' => ['leaf', 'receivable', 'Bank Account', true, 0],
            'receivable ignores inherited cash name' => ['group', 'receivable', 'Cash on Hand', true, 0],
        ];
    }

    #[DataProvider('edits')]
    public function test_edits_preserve_posted_cash_history(string $target, string $designation, string $edit, bool $allowed, int $balance): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['accounting.read', 'accounting.write'], 'sanctum');
        $company = Company::create([
            'name' => 'Cash Test', 'slug' => 'cash-test', 'status' => 'active',
            'timezone' => 'UTC', 'owner_user_id' => $user->id,
        ]);
        $this->withHeaders(['X-Company-ID' => $company->id]);

        $type = DB::table('account_types')->insertGetId([
            'code' => 'current-assets', 'name' => 'Current Assets', 'core_type' => 'asset', 'is_active' => true,
        ]);
        $detail = fn (string $code, string $name) => DB::table('detail_types')->insertGetId([
            'account_type_id' => $type, 'code' => $code, 'name' => $name, 'is_active' => true,
        ]);
        // Only neutral legacy metadata permits a name to determine cash status.
        $ordinary = $detail('legacy-asset', 'Other current asset');
        $receivable = $detail('accounts-receivable', 'Accounts Receivable');
        $cash = $detail('cash-in-hand', 'Till');
        $byName = $detail('legacy-bank', 'Bank Account');
        $asset = fn (string $code, string $name, ?Account $parent = null, ?int $leafDetail = null) => Account::factory()->create([
            'company_id' => $company->id, 'type' => 'asset', 'account_type_id' => $type,
            'detail_type_id' => $leafDetail ?? $ordinary, 'code' => $code, 'name' => $name,
            'is_posting' => $leafDetail !== null, 'parent_id' => $parent?->id, 'status' => 'active', 'is_contra' => false,
        ]);
        $root = $asset('1000', 'Cash in Bank');
        $group = $asset('1100', in_array($designation, ['group', 'detail name']) ? 'Petty Cash' : 'Branch', $designation === 'root' ? $root : null);
        $middle = $asset('1110', 'Counter', $group);
        $leaf = $asset('1111', in_array($designation, ['leaf', 'code']) ? 'Petty Cash' : 'Register', $middle, match ($designation) {
            'code' => $cash,
            'detail name' => $byName,
            'receivable' => $receivable,
            default => $ordinary,
        });
        $sales = Account::factory()->create([
            'company_id' => $company->id, 'code' => '4000', 'type' => 'revenue', 'is_posting' => true, 'is_contra' => false, 'status' => 'active',
        ]);
        $fund = FundSource::create(['company_id' => $company->id, 'name' => 'General', 'status' => 'active']);
        $entry = JournalEntry::create([
            'company_id' => $company->id, 'prefix' => 'JE', 'entry_number' => 1, 'entry_date' => '2026-01-15',
            'fund_source_id' => $fund->id, 'status' => 'posted', 'type' => 'general', 'amount' => 100,
        ]);
        foreach (['debit' => $leaf, 'credit' => $sales] as $side => $account) {
            JournalItem::create(['journal_entry_id' => $entry->id, 'account_id' => $account->id, 'type' => $side, 'amount' => 100]);
        }

        $report = fn (): TestResponse => $this->getJson('/api/v1/cash-flow?startDate=2026-01-01&endDate=2026-01-31');
        $report()->assertOk()->assertJsonPath('endingBalance', $balance);
        $account = $target === 'leaf' ? $leaf : $group;
        $before = $account->only(['type', 'name', 'status', 'account_type_id', 'detail_type_id', 'parent_id', 'is_posting']);
        $changes = match ($edit) {
            'move in' => ['parent_id' => $root->id],
            'move out' => ['parent_id' => null],
            'detail' => ['detail_type_id' => $cash],
            default => ['name' => $edit],
        };
        $response = $this->putJson("/api/v1/accounts/{$account->id}", $changes + $before);
        if ($allowed) {
            $response->assertOk();
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors('account');
        }
        $this->assertSame($allowed ? array_replace($before, $changes) : $before, $account->refresh()->only(array_keys($before)));
        $report()->assertOk()->assertJsonPath('endingBalance', $balance);
        $this->getJson('/api/v1/accounting/dashboard?startDate=2026-01-01&date=2026-01-31&summaryOnly=1')
            ->assertOk()->assertJsonPath('months.5.cashBalance', $balance ? '100.00' : null);
    }
}
