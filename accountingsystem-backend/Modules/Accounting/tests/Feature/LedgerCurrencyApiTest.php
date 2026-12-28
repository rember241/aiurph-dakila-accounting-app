<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Services\LedgerCurrency;
use Modules\Users\Models\Company;
use Modules\Users\Models\Role;
use Modules\Users\Models\TenantMembership;
use RuntimeException;
use Tests\TestCase;

final class LedgerCurrencyApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/accounting/ledger-currency';

    private const CONFIRM = ['code' => 'PHP', 'confirmed' => true];

    private const REVIEWED = self::CONFIRM + ['qualified_review' => true];

    private User $owner;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->company = Company::create([
            'name' => 'Reviewed Books', 'slug' => 'reviewed', 'owner_user_id' => $this->owner->id,
            'email' => 'private@example.org', 'timezone' => 'Asia/Manila',
        ]);
    }

    private function headersFor(User $actor): array
    {
        return [
            'X-Company-ID' => $this->company->id, 'X-Actor-ID' => (string) $actor->id,
            'X-Ledger-Version' => $this->getJson(self::URL)->assertOk()->json('data.version'),
        ];
    }

    private function entry(Company $company, string $date, string $status = 'posted'): JournalEntry
    {
        $scope = ['company_id' => $company->id];
        $entry = JournalEntry::create($scope + [
            'fund_source_id' => FundSource::create($scope + ['name' => 'Operations '.$date, 'status' => 'active'])->id,
            'entry_date' => $date, 'prefix' => 'JE', 'entry_number' => 1, 'status' => $status,
            'type' => 'general', 'amount' => '100.25', 'notes' => 'Confidential history',
        ]);
        foreach (['debit', 'credit'] as $type) {
            $entry->journalItems()->create([
                'account_id' => Account::factory()->create($scope + ['is_posting' => true, 'status' => 'active'])->id,
                'type' => $type, 'amount' => '100.25',
            ]);
        }

        return $entry;
    }

    public function test_upgrade_does_not_backfill_or_rewrite_books_and_rollback_preserves_used_declarations(): void
    {
        $migration = require __DIR__.'/../../database/migrations/2026_12_28_000001_create_ledger_currencies_table.php';
        $migration->down();
        $entry = $this->entry($this->company, '2025-01-01');
        $before = $entry->fresh()->getAttributes();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('ledger_currencies', ['company_id'], 'primary'));
        $this->assertDatabaseCount('ledger_currencies', 0);
        $this->assertSame($before, $entry->fresh()->getAttributes());

        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->patchJson(self::URL, self::REVIEWED, $this->headersFor($this->owner))->assertOk();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Retain confirmed ledger currencies');
        $migration->down();
    }

    public function test_qualified_confirmation_is_scoped_audited_once_and_never_changes_history(): void
    {
        $other = Company::create(['name' => 'Other', 'slug' => 'other', 'owner_user_id' => User::factory()->create()->id]);
        $this->entry($other, '2010-01-01');
        $this->entry($this->company, '2025-12-31', 'void');
        $entry = $this->entry($this->company, '2026-02-01');
        $this->entry($this->company, '2026-03-20', 'draft');
        $before = DB::table('journal_entries')->orderBy('id')->get();
        $lines = DB::table('journal_items')->orderBy('id')->get();
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->assertSame('PHP', $this->owner->fresh()->currency_code);
        $this->assertNull(LedgerCurrency::confirmedCode($this->company->id));
        $headers = $this->headersFor($this->owner);
        $this->getJson(self::URL)->assertExactJson(['data' => [
            'company_id' => $this->company->id, 'company_name' => 'Reviewed Books',
            'status' => 'unconfirmed', 'code' => null, 'version' => $headers['X-Ledger-Version'],
            'can_confirm' => true, 'entry_count' => 3, 'first_date' => '2025-12-31',
            'last_date' => '2026-03-20', 'requires_review' => true,
        ]]);
        foreach ([[], ['qualified_review' => false], ['qualified_review' => 1]] as $attestation) {
            $this->patchJson(self::URL, self::CONFIRM + $attestation, $headers)
                ->assertUnprocessable()->assertJsonValidationErrors('qualified_review');
        }
        $this->assertDatabaseCount('ledger_currencies', 0);
        $saved = $this->patchJson(self::URL, self::REVIEWED, $headers)->assertOk()
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.code', 'PHP')
            ->assertJsonPath('data.can_confirm', false)->assertJsonPath('data.requires_review', false);
        $this->assertNotSame($headers['X-Ledger-Version'], $saved->json('data.version'));
        $this->getJson(self::URL)->assertExactJson($saved->json());
        $this->patchJson(self::URL, self::REVIEWED, $headers)->assertOk()->assertExactJson($saved->json());
        $this->patchJson(self::URL, self::CONFIRM, $headers)->assertConflict();
        $this->patchJson(self::URL, self::REVIEWED, $this->headersFor($this->owner))->assertConflict();
        $this->assertSame('PHP', LedgerCurrency::confirmedCode($this->company->id));
        $this->assertNull(LedgerCurrency::confirmedCode($other->id));
        $this->assertDatabaseCount('ledger_currencies', 1);
        $this->assertEquals($before, DB::table('journal_entries')->orderBy('id')->get());
        $this->assertEquals($lines, DB::table('journal_items')->orderBy('id')->get());
        foreach (['debit', 'credit'] as $type) {
            $this->assertSame('100.25', (string) $entry->journalItems()->where('type', $type)->value('amount'));
        }
        $audit = AuditLog::query()->where('action', 'ledger_currency.confirmed')->sole();
        $this->assertSame($this->company->id, $audit->tenant_id);
        $this->assertSame($this->company->id, $audit->auditable_id);
        $this->assertSame($this->owner->id, $audit->user_id);
        $this->assertNull($audit->before);
        $this->assertNull($audit->after);
        $this->assertTrue($audit->meta['qualified_review']);
        $this->assertSame('PHP', $audit->meta['code']);
        $this->assertSame($this->company->id, $audit->meta['company_id']);
        $this->assertSame((string) $this->owner->id, $audit->meta['user_id']);
        $this->assertSame($headers['X-Ledger-Version'], $audit->meta['review_version']);
        $this->assertSame(DB::table('ledger_currencies')->value('version'), $audit->meta['version']);
        foreach (['private@example.org', 'Reviewed Books', 'Confidential history', '100.25', $entry->id] as $value) {
            $this->assertStringNotContainsString($value, json_encode($audit->meta, JSON_THROW_ON_ERROR));
        }
    }

    public function test_readers_only_receive_permitted_activity_and_no_role_can_substitute_for_owner(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->patchJson(self::URL, self::CONFIRM)->assertUnauthorized();
        $member = User::factory()->create();
        $membership = TenantMembership::create([
            'tenant_id' => $this->company->id, 'user_id' => $member->id, 'status' => 'active', 'joined_at' => now(),
        ]);
        $role = Role::create([
            'key' => 'admin', 'name' => 'Admin', 'tenant_id' => $this->company->id, 'status' => 'active',
            'access_level' => 'write', 'permission_scope' => 'global', 'module_permissions' => ['roles' => ['read']],
        ]);
        $membership->roles()->attach($role->id);
        Sanctum::actingAs($member, ['*'], 'sanctum');
        $this->getJson(self::URL)->assertForbidden();
        $role->update(['module_permissions' => ['journal' => ['read']]]);
        $this->getJson(self::URL.'?summary=1')->assertOk()->assertExactJson(['data' => [
            'company_id' => $this->company->id, 'status' => 'unconfirmed', 'code' => null, 'can_confirm' => false,
        ]]);
        $before = $this->getJson(self::URL)->assertOk()->json();
        $this->entry($this->company, '2026-01-01');
        $this->getJson(self::URL)->assertExactJson($before)->assertJsonPath('data.can_confirm', false)
            ->assertJsonPath('data.entry_count', null)->assertJsonPath('data.first_date', null)
            ->assertJsonPath('data.last_date', null)->assertJsonPath('data.requires_review', false);
        $this->patchJson(self::URL, self::REVIEWED, $this->headersFor($member))->assertForbidden();
        $role->update(['module_permissions' => ['accounting' => ['read', 'write']]]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.entry_count', 1)
            ->assertJsonPath('data.can_confirm', false)->assertJsonPath('data.first_date', '2026-01-01');
        $this->patchJson(self::URL, self::REVIEWED, $this->headersFor($member))->assertForbidden();
        $this->assertDatabaseCount('ledger_currencies', 0);
    }

    public function test_summary_reads_only_declaration_and_access_not_the_ledger(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->entry($this->company, '2026-02-01');
        DB::enableQueryLog();
        try {
            $this->getJson(self::URL.'?summary=1')->assertOk()->assertExactJson(['data' => [
                'company_id' => $this->company->id, 'status' => 'unconfirmed', 'code' => null, 'can_confirm' => true,
            ]]);
            $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
            $this->assertStringNotContainsString('journal_entries', $queries);
            $this->assertStringNotContainsString('journal_items', $queries);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->patchJson(self::URL, self::REVIEWED, $this->headersFor($this->owner))->assertOk();
        $this->getJson(self::URL.'?summary=1')->assertOk()->assertExactJson(['data' => [
            'company_id' => $this->company->id, 'status' => 'confirmed', 'code' => 'PHP', 'can_confirm' => false,
        ]]);
    }

    public function test_an_inactive_actor_cannot_reuse_a_previously_active_session_for_summary_review_or_confirmation(): void
    {
        Sanctum::actingAs($this->owner->refresh(), [], 'sanctum');
        $headers = $this->headersFor($this->owner);
        DB::table('users')->where('id', $this->owner->id)->update(['status' => 'inactive']);
        $this->assertSame('active', $this->owner->status);
        $this->getJson(self::URL.'?summary=1', $headers)->assertForbidden()->assertJsonMissingPath('data');
        $this->getJson(self::URL, $headers)->assertForbidden()->assertJsonMissingPath('data');
        $this->patchJson(self::URL, self::CONFIRM, $headers)->assertForbidden();
        $this->assertDatabaseCount('ledger_currencies', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'ledger_currency.confirmed']);
    }

    public function test_one_malformed_historical_date_prevents_confirmation_even_with_qualified_review(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->entry($this->company, '2025-01-01');
        $bad = $this->entry($this->company, '2026-02-01', 'void');
        DB::table('journal_entries')->where('id', $bad->id)->update([
            'entry_date' => DB::getDriverName() === 'pgsql' ? 'infinity' : '2026-02-30',
        ]);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.can_confirm', false)
            ->assertJsonPath('data.entry_count', 2)->assertJsonPath('data.first_date', null)->assertJsonPath('data.last_date', null);
        $this->patchJson(self::URL, self::REVIEWED, $this->headersFor($this->owner))->assertConflict();
        $this->assertDatabaseCount('ledger_currencies', 0);
    }

    public function test_empty_ledger_still_requires_explicit_code_confirmation_and_matching_context(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $headers = $this->headersFor($this->owner);
        foreach (['X-Actor-ID', 'X-Company-ID'] as $key) {
            $this->patchJson(self::URL, self::CONFIRM, array_diff_key($headers, [$key => true]))->assertConflict();
        }
        foreach (['X-Actor-ID' => '99999', 'X-Company-ID' => (string) Str::uuid(), 'X-Tenant-ID' => (string) Str::uuid()] as $key => $value) {
            $this->patchJson(self::URL, self::CONFIRM, [$key => $value] + $headers)
                ->assertConflict()->assertHeader('X-Session-Changed', '1');
        }
        $this->patchJson(self::URL, self::CONFIRM, array_diff_key($headers, ['X-Ledger-Version' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('X-Ledger-Version');
        foreach ([['confirmed' => false], ['confirmed' => 1], ['confirmed' => 'true'], ['code' => 'USD'], ['company_id' => null]] as $bad) {
            $this->patchJson(self::URL, $bad + self::CONFIRM, $headers)->assertUnprocessable();
        }
        $this->patchJson(self::URL.'?confirmed=1', ['code' => 'PHP'], $headers)->assertUnprocessable();
        $this->patchJson(self::URL, ['code' => 'PHP'], $headers)->assertUnprocessable();
        $this->patchJson(self::URL, ['confirmed' => true], $headers)->assertUnprocessable();
        $this->assertDatabaseCount('ledger_currencies', 0);
        $this->patchJson(self::URL, self::CONFIRM, $headers)->assertOk()
            ->assertJsonPath('data.entry_count', 0)->assertJsonPath('data.first_date', null)
            ->assertJsonPath('data.last_date', null)->assertJsonPath('data.code', 'PHP');
    }

    public function test_version_covers_new_entries_company_name_and_same_count_header_and_line_edits(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $headers = $this->headersFor($this->owner);
        $entry = $this->entry($this->company, '2026-02-01', 'draft');
        $this->patchJson(self::URL, self::REVIEWED, $headers)->assertConflict();
        foreach ([
            fn () => DB::table('journal_items')->where('journal_entry_id', $entry->id)->update(['description' => 'Edited']),
            fn () => DB::table('journal_entries')->where('id', $entry->id)->update(['notes' => 'Edited']),
            fn () => $this->company->update(['name' => 'Renamed']),
        ] as $change) {
            $headers = $this->headersFor($this->owner);
            $change();
            $this->patchJson(self::URL, self::REVIEWED, $headers)->assertConflict()->assertHeaderMissing('X-Session-Changed');
        }
        $this->assertDatabaseCount('ledger_currencies', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'ledger_currency.confirmed']);
    }

    public function test_malformed_evidence_is_unconfirmed_and_not_overwritable(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $headers = $this->headersFor($this->owner);
        DB::table('ledger_currencies')->insert([
            'company_id' => $this->company->id, 'code' => 'USD', 'version' => (string) Str::uuid(),
            'confirmed_by' => $this->owner->id, 'confirmed_at' => now(),
        ]);
        $this->assertNull(LedgerCurrency::confirmedCode($this->company->id));
        DB::table('ledger_currencies')->update(['code' => 'PHP', 'version' => '']);
        $this->assertNull(LedgerCurrency::confirmedCode($this->company->id));
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.status', 'unconfirmed')
            ->assertJsonPath('data.code', null)->assertJsonPath('data.can_confirm', false);
        $this->patchJson(self::URL, self::CONFIRM, $headers)->assertConflict();
    }

    public function test_uuid_missing_audit_and_altered_attestation_fail_closed_on_reports_exports_and_retries(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->entry($this->company, '2026-02-01');
        $headers = $this->headersFor($this->owner);
        $this->patchJson(self::URL, self::REVIEWED, $headers)->assertOk();
        $audit = AuditLog::where('action', 'ledger_currency.confirmed')->sole();
        $version = $audit->meta['version'];
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $version);
        $url = '/api/v1/trial-balance';
        $date = '?date=2026-02-28';
        $confirmed = $this->getJson($url.$date)->assertOk()->assertHeader('X-Report-Currency-Code', 'PHP')
            ->headers->get('X-Report-Version');
        $download = $url.'/download'.$date.'&fileType=csv';
        $uuid = (string) Str::uuid();
        foreach ([
            [$uuid, ['version' => $uuid]],
            [$version, ['qualified_review' => false]],
            [$version, null],
        ] as [$stored, $change]) {
            DB::table('ledger_currencies')->where('company_id', $this->company->id)->update(['version' => $stored]);
            if ($change === null) {
                $audit->delete();
            } else {
                DB::table('audit_logs')->where('id', $audit->id)->update(['meta' => json_encode($change + $audit->meta, JSON_THROW_ON_ERROR)]);
            }
            $this->assertNull(LedgerCurrency::confirmedCode($this->company->id));
            foreach ([self::URL, self::URL.'?summary=1'] as $path) {
                $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'unconfirmed')
                    ->assertJsonPath('data.code', null)->assertJsonPath('data.can_confirm', false);
            }
            $this->patchJson(self::URL, self::REVIEWED, $headers)->assertConflict();
            $report = $this->getJson($url.$date)->assertOk()->assertHeader('X-Report-Currency-Status', 'unconfirmed')
                ->assertHeaderMissing('X-Report-Currency-Code');
            $this->get($download, ['X-Report-Version' => $confirmed])->assertConflict()->assertHeaderMissing('Content-Disposition');
            $csv = $this->get($download, ['X-Report-Version' => $report->headers->get('X-Report-Version')])
                ->assertOk()->assertDownload();
            $text = file_get_contents($csv->baseResponse->getFile()->getPathname());
            $this->assertStringContainsString($report->headers->get('X-Report-Currency-Review'), $text);
            $this->assertStringNotContainsString('Amounts in PHP', $text);
        }
    }

    public function test_declaration_must_match_the_audited_company_user_code_version_and_boolean(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $headers = $this->headersFor($this->owner);
        $this->patchJson(self::URL, self::CONFIRM, $headers)->assertOk();
        $audit = AuditLog::where('action', 'ledger_currency.confirmed')->sole();
        $other = User::factory()->create();
        $otherCompany = Company::create(['name' => 'Other', 'slug' => 'other', 'owner_user_id' => $other->id]);

        foreach ([
            'company_id' => $otherCompany->id, 'user_id' => (string) $other->id, 'code' => 'USD',
            'version' => str_repeat('0', 64), 'review_version' => str_repeat('a', 64), 'qualified_review' => 0,
        ] as $field => $invalid) {
            DB::table('audit_logs')->where('id', $audit->id)->update([
                'meta' => json_encode([$field => $invalid] + $audit->meta, JSON_THROW_ON_ERROR),
            ]);
            $this->assertNull(LedgerCurrency::confirmedCode($this->company->id), $field);
        }
        DB::table('audit_logs')->where('id', $audit->id)->update(['meta' => $audit->getRawOriginal('meta')]);
        foreach ([
            'action' => 'company_settings.updated', 'user_id' => $other->id, 'tenant_id' => $otherCompany->id,
            'auditable_id' => $otherCompany->id, 'auditable_type' => User::class,
        ] as $field => $invalid) {
            DB::table('audit_logs')->where('id', $audit->id)->update([$field => $invalid]);
            $this->assertNull(LedgerCurrency::confirmedCode($this->company->id), $field);
            DB::table('audit_logs')->where('id', $audit->id)->update([$field => $audit->getRawOriginal($field)]);
        }
        // New postings do not retroactively require qualified review of an empty ledger.
        $this->entry($this->company, '2026-02-01');
        $this->assertSame('PHP', LedgerCurrency::confirmedCode($this->company->id));
        $this->patchJson(self::URL, self::CONFIRM, $headers)->assertOk()->assertJsonPath('data.entry_count', 1);
        $this->assertSame(1, AuditLog::where('action', 'ledger_currency.confirmed')->count());
        $audit->replicate()->save();
        $this->assertNull(LedgerCurrency::confirmedCode($this->company->id));
    }

    public function test_silently_missing_audit_also_rolls_back_the_declaration(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->mock(AuditLogService::class)->shouldReceive('recordCompanyScoped')->once()->andReturnNull();
        $this->patchJson(self::URL, self::CONFIRM, $this->headersFor($this->owner))->assertStatus(500);
        $this->assertDatabaseCount('ledger_currencies', 0);
    }

    public function test_failed_audit_rolls_back_the_declaration(): void
    {
        Sanctum::actingAs($this->owner, [], 'sanctum');
        $this->mock(AuditLogService::class)->shouldReceive('recordCompanyScoped')
            ->once()->andThrow(new RuntimeException('Audit unavailable'));
        $this->patchJson(self::URL, self::CONFIRM, $this->headersFor($this->owner))->assertStatus(500);
        $this->assertDatabaseCount('ledger_currencies', 0);
    }
}
