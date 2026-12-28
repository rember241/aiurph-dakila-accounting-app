<?php

namespace Modules\Accounting\Services;

use App\Models\User;
use App\Services\Audit\AuditLogService;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Users\Models\Company;
use Modules\Users\Models\Tenant;
use Modules\Users\Services\Companies\CompanyContextService;

final class LedgerCurrency
{
    private const ACTION = 'ledger_currency.confirmed';

    private const DIGEST = '/\A[a-f0-9]{64}\z/';

    private const STALE = 'The ledger changed. Reload and review the company and its activity again.';

    public function __construct(
        private readonly CompanyContextService $context,
        private readonly AuditLogService $audit,
    ) {}

    public static function confirmedCode(string $companyId): ?string
    {
        return Str::isUuid($companyId) ? self::code(self::declaration($companyId)) : null;
    }

    private static function declaration(string $companyId): ?object
    {
        // Keep an orphan declaration visible to the write guard. A single indexed
        // lookup also detects ambiguous evidence without scanning journals.
        $rows = DB::table('ledger_currencies as d')
            ->leftJoin('audit_logs as a', function (JoinClause $join) use ($companyId): void {
                $join->on('a.tenant_id', '=', 'd.company_id')
                    ->on('a.user_id', '=', 'd.confirmed_by')
                    ->where('a.auditable_type', (new Company)->getMorphClass())
                    ->where('a.auditable_id', $companyId)
                    ->where('a.action', self::ACTION)
                    ->whereNull('a.before')->whereNull('a.after');
            })
            ->where('d.company_id', $companyId)
            ->limit(2)->get(['d.*', 'a.meta as evidence']);
        $row = $rows->first();
        if ($rows->count() > 1) {
            $row->evidence = null;
        }

        return $row;
    }

    private static function code(?object $row): ?string
    {
        if ($row?->code !== 'PHP' || $row->confirmed_by <= 0 || ! AccountingDay::validTimestamp($row->confirmed_at)
            || ! preg_match(self::DIGEST, $row->version)) {
            return null;
        }

        $meta = json_decode($row->evidence ?? '', true);
        if (! is_array($meta) || ($meta['company_id'] ?? null) !== $row->company_id
            || ($meta['user_id'] ?? null) !== (string) $row->confirmed_by
            || ($meta['code'] ?? null) !== $row->code || ($meta['version'] ?? null) !== $row->version
            || ! is_bool($meta['qualified_review'] ?? null) || ! is_string($meta['review_version'] ?? null)
            || ! preg_match(self::DIGEST, $meta['review_version'])) {
            return null;
        }

        // Bind the original attestation, not the current count: a company can
        // confirm an empty ledger during setup and start posting afterwards.
        $expected = self::intent($row->company_id, $row->confirmed_by, $meta['review_version'], $meta['qualified_review']);

        return hash_equals($row->version, $expected) ? 'PHP' : null;
    }

    private static function intent(string $companyId, int $actorId, string $reviewVersion, bool $qualified): string
    {
        return hash('sha256', serialize([$companyId, $actorId, 'PHP', $reviewVersion, $qualified]));
    }

    /** Called inside the financial read snapshot. Journal-only access never exposes activity. */
    public function review(User $actor, string $companyId, bool $summary = false): array
    {
        // A previously authenticated session can outlive account suspension.
        $actor = User::query()->findOrFail($actor->getKey(), ['id', 'company_id', 'status']);
        abort_unless($actor->status === 'active', 403);
        $company = Company::query()->findOrFail($companyId, ['id', 'name', 'owner_user_id', 'status']);
        $accounting = $this->context->userHasAbility($actor, $company, 'accounting.read');
        abort_unless($accounting || $this->context->userHasAbility($actor, $company, 'journal.read'), 403);

        $row = self::declaration($companyId);
        $canConfirm = ! $row && $accounting && $company->status === 'active'
            && $this->context->userHasFullAccess($actor, $company);
        if ($summary) {
            return $this->summary($company, self::code($row), $canConfirm);
        }

        $activity = $accounting ? $this->activity($companyId) : null;
        $canConfirm = $canConfirm && $activity->entry_count === $activity->dated_count;
        $version = $canConfirm
            ? self::reviewVersion($company, $actor, $this->history($companyId)['digest'])
            : hash('sha256', serialize([$companyId, $row?->version]));

        return $this->response($company, self::code($row), $canConfirm, $version, $activity);
    }

    /** The setup review is for an empty ledger only, inside the original creation transaction. */
    public function confirmForSetup(User $actor, Tenant $company): void
    {
        $this->confirm($actor, $company->id, self::reviewVersion($company, $actor, hash('sha256', '')), false);
    }

    public function confirm(User $actor, string $companyId, string $version, bool $qualified): array
    {
        return DB::transaction(function () use ($actor, $companyId, $version, $qualified) {
            // The final count must see commits made while waiting for the tenant.
            // Setup already owns an outer transaction for a brand-new company.
            if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }

            // Journal writers lock headers then lines before their audit references the
            // user and tenant. Keep that order and allow concurrent user FK checks.
            $history = self::declaration($companyId) ? null : $this->history($companyId, lock: true);
            $owner = User::query()->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)
                ->findOrFail($actor->getKey());
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            abort_unless($owner->status === 'active' && $company->status === 'active'
                && $this->context->userHasFullAccess($owner, $company)
                && $this->context->userHasAbility($owner, $company, 'accounting.read'), 403);

            $activity = $this->activity($companyId);
            $intent = self::intent($companyId, $owner->id, $version, $qualified);
            $existing = self::declaration($companyId);
            if ($existing) {
                // Only an identical retry of the winning review succeeds. Never update a declaration.
                abort_unless(self::code($existing) && (string) $existing->confirmed_by === (string) $owner->id
                    && hash_equals($existing->version, $intent), 409, 'This ledger already has a declaration. Reload to review it.');
            } else {
                // FOR UPDATE on each header prevents new lines via the FK. The company
                // lock now fences new headers. A fresh count catches inserts committed
                // while acquiring these locks; previously locked rows cannot disappear.
                abort_unless($activity->entry_count === $activity->dated_count, 409,
                    'Resolve invalid journal dates before confirming the ledger currency.');
                abort_unless($history && $activity->entry_count === $history['count']
                    && hash_equals(self::reviewVersion($company, $owner, $history['digest']), $version), 409, self::STALE);
                if ($activity->entry_count && ! $qualified) {
                    throw ValidationException::withMessages([
                        'qualified_review' => 'Existing activity requires qualified accounting review before confirmation.',
                    ]);
                }

                DB::table('ledger_currencies')->insert([
                    'company_id' => $companyId, 'code' => 'PHP', 'version' => $intent,
                    'confirmed_by' => $owner->id, 'confirmed_at' => now(),
                ]);
                $this->audit->recordCompanyScoped(self::ACTION, $company, meta: [
                    'company_id' => $companyId, 'user_id' => (string) $owner->id, 'code' => 'PHP',
                    'version' => $intent, 'review_version' => $version, 'qualified_review' => $qualified,
                ]);
                if (self::confirmedCode($companyId) !== 'PHP') {
                    throw new LogicException('Ledger currency audit evidence was not recorded correctly.');
                }
            }

            return $this->response($company, 'PHP', false, hash('sha256', serialize([$companyId, $intent])), $activity);
        }, 3);
    }

    private static function reviewVersion(Tenant $company, User $actor, string $digest): string
    {
        return hash('sha256', serialize([$company->id, $company->name, $actor->id, $digest]));
    }

    /** Bind raw headers and distributions, including same-second edits, without rounding or loading models. */
    private function history(string $companyId, bool $lock = false): array
    {
        $entries = DB::table('journal_entries')->where('company_id', $companyId);
        $lines = DB::table('journal_items')->whereIn('journal_entry_id', (clone $entries)->select('id'));
        if ($lock) {
            $entries->lockForUpdate();
            $lines->lockForUpdate();
        }

        $digest = hash_init('sha256');
        $count = 0;
        foreach ($entries->orderBy('id')->cursor() as $entry) {
            hash_update($digest, serialize((array) $entry));
            $count++;
        }
        foreach ($lines->orderBy('id')->cursor() as $line) {
            hash_update($digest, serialize((array) $line));
        }

        return ['count' => $count, 'digest' => hash_final($digest)];
    }

    private function activity(string $companyId): object
    {
        $day = AccountingDay::sql('entry_date');

        $activity = DB::table('journal_entries')->where('company_id', $companyId)
            ->selectRaw("count(*) as entry_count, count($day) as dated_count, min($day) as first_date, max($day) as last_date")
            ->first();
        if ($activity->entry_count !== $activity->dated_count) {
            $activity->first_date = $activity->last_date = null;
        }

        return $activity;
    }

    private function summary(Company $company, ?string $code, bool $canConfirm): array
    {
        return [
            'company_id' => $company->id, 'status' => $code ? 'confirmed' : 'unconfirmed',
            'code' => $code, 'can_confirm' => $canConfirm,
        ];
    }

    private function response(Company $company, ?string $code, bool $canConfirm, string $version, ?object $activity): array
    {
        return $this->summary($company, $code, $canConfirm) + [
            'company_name' => $company->name, 'version' => $version,
            'entry_count' => $activity?->entry_count,
            'first_date' => $activity?->first_date, 'last_date' => $activity?->last_date,
            'requires_review' => ! $code && $activity?->entry_count > 0,
        ];
    }
}
