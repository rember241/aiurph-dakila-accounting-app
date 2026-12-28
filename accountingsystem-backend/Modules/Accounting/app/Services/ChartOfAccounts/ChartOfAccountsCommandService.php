<?php

namespace Modules\Accounting\Services\ChartOfAccounts;

use App\Services\Audit\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Services\CashFlow\CashAccountTypes;
use Modules\Accounting\Services\CurrentTenantContext;
use RuntimeException;
use Throwable;


/**
 * Class ChartOfAccountsCommandService
 *
 * Service for handling account commands: create, update and delete.
 *
 * IMPROVEMENTS
 * - Add https request header codes
 *
 * @package Modules\Accounting\Services\Accounts
 */
class ChartOfAccountsCommandService
{
    private const TYPE_BASE_CODE = [
        'asset' => 1000,
        'liability' => 2000,
        'equity' => 3000,
        'revenue' => 4000,
        'expense' => 5000,
    ];

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly CurrentTenantContext $currentTenantContext,
    )
    {
    }

    private function ensureNotSystem(Account $account): void
    {
        if ($account->is_system) {
            throw new RuntimeException('System account is locked and cannot be updated or deleted.');
        }
    }

    /**
     * Chooses a sensible system parent when the user creates a posting account.
     *
     * The chart template owns the non-posting hierarchy. Attaching new accounts
     * under the matching detail/type node keeps reports grouped correctly.
     */
    private function assignDefaultParentIfMissing(array &$payload, string $tenantId): void
    {
        $parentId = $payload['parent_id'] ?? null;
        if (!empty($parentId)) {
            return;
        }

        $type = (string)($payload['type'] ?? '');
        if ($type === '') {
            return;
        }

        $detailTypeId = (int)($payload['detail_type_id'] ?? 0);
        if ($detailTypeId > 0) {
            $detailNode = Account::query()
                ->forTenant($tenantId)
                ->select(['id'])
                ->where('type', $type)
                ->where('is_system', true)
                ->where('is_posting', false)
                ->where('detail_type_id', $detailTypeId)
                ->orderBy('created_at')
                ->first();

            if ($detailNode) {
                $payload['parent_id'] = $detailNode->id;
                return;
            }
        }

        $accountTypeId = (int)($payload['account_type_id'] ?? 0);
        if ($accountTypeId > 0) {
            $accountTypeNode = Account::query()
                ->forTenant($tenantId)
                ->select(['id'])
                ->where('type', $type)
                ->where('is_system', true)
                ->where('is_posting', false)
                ->where('account_type_id', $accountTypeId)
                ->whereNull('detail_type_id')
                ->orderBy('created_at')
                ->first();

            if ($accountTypeNode) {
                $payload['parent_id'] = $accountTypeNode->id;
                return;
            }
        }

        $root = Account::query()
            ->forTenant($tenantId)
            ->select(['id'])
            ->where('type', $type)
            ->where('is_system', true)
            ->where('is_posting', false)
            ->whereNull('parent_id')
            ->orderBy('created_at')
            ->first();

        if ($root) {
            $payload['parent_id'] = $root->id;
        }
    }

    /**
     * Protects the chart hierarchy from cross-type parents and cycles.
     *
     * Posting accounts are leaves in this ERP, so they cannot be selected as
     * parents for other accounts.
     */
    private function validateParentPlacement(array $payload, string $tenantId, ?Account $account = null): void
    {
        $parentId = $payload['parent_id'] ?? null;
        if (empty($parentId)) {
            return;
        }

        $parent = Account::query()
            ->forTenant($tenantId)
            ->select(['id', 'type', 'is_posting', 'parent_id'])
            ->find($parentId);

        if (!$parent) {
            throw ValidationException::withMessages([
                'parent_id' => 'Parent account does not exist.',
            ]);
        }

        if ($account && $parent->id === $account->id) {
            throw ValidationException::withMessages([
                'parent_id' => 'Account cannot be its own parent.',
            ]);
        }

        $targetType = (string)($payload['type'] ?? $account?->type ?? '');
        if ($targetType !== '' && $parent->type !== $targetType) {
            throw ValidationException::withMessages([
                'parent_id' => 'Parent account must match the selected account type.',
            ]);
        }

        if ((bool)$parent->is_posting) {
            throw ValidationException::withMessages([
                'parent_id' => 'Posting accounts cannot be used as parent accounts.',
            ]);
        }

        if (!$account) {
            return;
        }

        $cursor = $parent;
        $seen = [$account->id => true];
        while ($cursor->parent_id) {
            $seen[$cursor->id] = true;
            if (isset($seen[$cursor->parent_id])) {
                throw ValidationException::withMessages([
                    'parent_id' => 'Invalid hierarchy. This parent selection creates a cycle.',
                ]);
            }

            $next = Account::query()
                ->forTenant($tenantId)
                ->select(['id', 'parent_id'])
                ->find($cursor->parent_id);

            if (!$next) {
                break;
            }

            $cursor = $next;
        }
    }


    /**
     * @throws Throwable
     */
    public function create(array $payload): Account
    {
        $tenantId = $this->currentTenantContext->id();

        unset($payload['is_system']);
        $payload['is_system'] = false;
        $payload['company_id'] = $tenantId;
        $payload['tenant_id'] = $tenantId;

        return DB::transaction(function () use ($payload, $tenantId) {
            $this->lockChart($tenantId);
            $this->assignDefaultParentIfMissing($payload, $tenantId);
            $this->validateParentPlacement($payload, $tenantId);
            // Serialize creators even for a company's first account, where no
            // existing chart row could be locked. A preview never takes this lock.
            DB::table('tenants')->where('id', $tenantId)
                ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->first();
            $payload['code'] = $this->previewCode($payload)['code'];
            if (isset($payload['expected_code']) && $payload['expected_code'] !== $payload['code']) {
                throw ValidationException::withMessages(['expected_code' => 'The next account code changed. Review the refreshed code before creating the account.']);
            }
            unset($payload['expected_code']);

            $account = Account::create($payload);
            $this->auditLogService->recordTenantScoped(
                'account.created',
                $account,
                null,
                $account->only(['company_id', 'tenant_id', 'code', 'name', 'type', 'status', 'normal_balance', 'parent_id', 'is_posting', 'is_contra', 'contra_account_id', 'description', 'account_type_id', 'detail_type_id']),
                ['request_id' => request()->header('X-Request-ID')]
            );

            return $account;
        });
    }

    public function previewCode(array $payload): array
    {
        $tenantId = $this->currentTenantContext->companyId();
        $type = (string) ($payload['type'] ?? '');
        $accountTypeId = (int) ($payload['account_type_id'] ?? 0);
        $detailTypeId = (int) ($payload['detail_type_id'] ?? 0);
        $baseCode = self::TYPE_BASE_CODE[$type] ?? null;
        if ($baseCode === null) {
            throw ValidationException::withMessages([
                'type' => 'Unsupported account type for code generation.',
            ]);
        }

        $accountType = DB::table('account_types')
            ->select(['id', 'code', 'core_type'])
            ->where('id', $accountTypeId)
            ->first();

        if (!$accountType || $accountType->core_type !== $type) {
            throw ValidationException::withMessages([
                'account_type_id' => 'Account type does not belong to selected core type.',
            ]);
        }

        $detailType = DB::table('detail_types')
            ->select(['id', 'code', 'account_type_id'])
            ->where('id', $detailTypeId)
            ->first();

        if (!$detailType || (int)$detailType->account_type_id !== $accountTypeId) {
            throw ValidationException::withMessages([
                'detail_type_id' => 'Detail type does not belong to selected account type.',
            ]);
        }

        $lastCode = $baseCode + 999;
        $accounts = Account::query()->forTenant($tenantId)
            ->whereBetween('code', [(string) $baseCode, (string) $lastCode])
            ->get(['code', 'type']);

        // Keep the normal next-in-type sequence. Imported charts can have
        // another type occupying that number, or a gap below the range end.
        $occupied = [];
        $nextCode = $baseCode;
        foreach ($accounts as $account) {
            if (! preg_match('/^\d{4}$/D', $account->code)) {
                continue;
            }
            $code = (int) $account->code;
            $occupied[$code] = true;
            if ($account->type === $type) {
                $nextCode = max($nextCode, $code + 1);
            }
        }

        $skipped = [];
        for ($i = 0; $i < 1000; $i++) {
            if ($nextCode > $lastCode) {
                $nextCode = $baseCode;
            }
            if (! isset($occupied[$nextCode])) {
                return ['code' => (string) $nextCode, 'skipped_codes' => $skipped];
            }
            $skipped[] = (string) $nextCode++;
        }

        throw ValidationException::withMessages([
            'type' => "No more available {$type} account codes in {$baseCode}-{$lastCode}.",
        ]);
    }

    /**
     * @throws Throwable
     */
    public function update(Account $account, array $payload): Account
    {
        $tenantId = $this->currentTenantContext->id();

        unset($payload['is_system'], $payload['code'], $payload['company_id'], $payload['tenant_id']);

        return DB::transaction(function () use ($account, $payload, $tenantId) {
            $this->lockChart($tenantId);
            $account = Account::query()->forCompany($tenantId)->lockForUpdate()->findOrFail($account->getKey());
            $this->ensureNotSystem($account);
            $this->validateParentPlacement($payload, $tenantId, $account);
            $before = $account->only(['company_id', 'tenant_id', 'code', 'name', 'type', 'status', 'normal_balance', 'parent_id', 'is_posting', 'is_contra', 'contra_account_id', 'description', 'account_type_id', 'detail_type_id']);
            $account->fill($payload);
            $classificationChanged = $account->isDirty([
                'type', 'normal_balance', 'account_type_id', 'detail_type_id', 'is_posting',
                'is_contra', 'contra_account_id', 'parent_id',
            ]);
            if ($account->isDirty('name') && $account->type === 'asset') {
                $original = (string) $account->getOriginal('name');
                $classificationChanged = $classificationChanged
                    || (strtolower(trim($original, ' ')) === 'input vat') !== (strtolower(trim($account->name, ' ')) === 'input vat');
            }
            if (($classificationChanged || $account->isDirty('status')) && $this->hasArchivedCompanyReference($account)) {
                throw ValidationException::withMessages(['account' => 'This account is referenced by archived company records. Its classification and status are protected.']);
            }
            $this->protectJournalHistory($account, $tenantId, $classificationChanged);
            $account->save();
            $fresh = $account->fresh();

            $this->auditLogService->recordTenantScoped(
                'account.updated',
                $fresh,
                $before,
                $fresh->only(['company_id', 'tenant_id', 'code', 'name', 'type', 'status', 'normal_balance', 'parent_id', 'is_posting', 'is_contra', 'contra_account_id', 'description', 'account_type_id', 'detail_type_id']),
                ['request_id' => request()->header('X-Request-ID')]
            );

            return $fresh;
        });
    }


    private function lockChart(string $companyId): void
    {
        // Serialize company chart writers, not journal postings. In particular,
        // two concurrent edits must not each rely on the other's cash marker.
        if (DB::getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['accounting.chart', $companyId]);
        }
    }

    private function protectJournalHistory(Account $account, string $companyId, bool $structural): void
    {
        if (! $structural && CashAccountTypes::matchesReportName((string) $account->getOriginal('name'))
            === CashAccountTypes::matchesReportName((string) $account->name)) {
            return;
        }

        $chart = CashAccountTypes::chart($companyId);
        if ($structural) {
            // The existing prohibition on moving used accounts applies equally
            // when the move or reclassification happens above the posting leaf.
            $affected = CashAccountTypes::subtreeIds($chart, [$account->id]);
        } else {
            // A matching detail or another ancestor may still designate cash.
            $before = CashAccountTypes::cashAccountIds($chart);
            $chart->get($account->id)->name = $account->name;
            $after = CashAccountTypes::cashAccountIds($chart);
            $affected = array_merge(array_diff($before, $after), array_diff($after, $before));
        }

        if ($affected === []) {
            return;
        }

        // Wait for in-flight postings, then check activity in a fresh statement.
        Account::query()->forCompany($companyId)->whereKey($affected)
            ->orderBy('id')->lockForUpdate()->get(['id']);
        if (DB::table('journal_items')->whereIn('account_id', $affected)->exists()) {
            throw ValidationException::withMessages(['account' => 'Accounts with journal activity cannot be reclassified or moved.']);
        }
    }

    /**
     * Delete account with business rule checks.
     *
     * @throws Throwable
     */
    public function delete(Account $account): void
    {
        $tenantId = $this->currentTenantContext->companyId();

        DB::transaction(function () use ($account, $tenantId) {
            $this->lockChart($tenantId);
            $account = Account::query()->forCompany($tenantId)->lockForUpdate()->findOrFail($account->getKey());
            $this->ensureNotSystem($account);
            $this->ensureAccountCanBeDeleted($account);
            $this->auditLogService->recordTenantScoped(
                'account.delete',
                $account,
                $account->only(['company_id', 'tenant_id', 'code', 'name', 'type', 'status', 'normal_balance', 'parent_id', 'is_posting', 'is_contra', 'contra_account_id', 'description', 'account_type_id', 'detail_type_id']),
                [],
                ['request_id' => request()->header('X-Request-ID')]
            );
            $account->delete();
        });
    }

    private function ensureAccountCanBeDeleted(Account $account): void
    {
        // The account is already locked and scoped. Even an inconsistent
        // historical foreign key must prevent a cascading change elsewhere.
        $hasChildren = Account::query()
            ->where('parent_id', $account->id)
            ->exists();
        if ($hasChildren) {
            throw new RuntimeException('Account has sub-accounts and cannot be deleted.');
        }

        $isContraBase = Account::query()
            ->where('contra_account_id', $account->id)
            ->exists();
        if ($isContraBase) {
            throw new RuntimeException('Account is used as a contra-account by another account. Remove that relationship before deleting it.');
        }

        if ($account->journalItems()->exists()) {
            throw new RuntimeException('Account already has journal activity and cannot be deleted.');
        }

        if ($this->hasArchivedCompanyReference($account) || $this->hasLegacyReference($account)) {
            throw new RuntimeException('This account is referenced by archived records and cannot be deleted.');
        }
    }

    private function hasArchivedCompanyReference(Account $account): bool
    {
        $accountId = (string) $account->getKey();
        $fields = array_intersect(Schema::getColumnListing('tenants'), [
            'default_accounts_receivable_account_id',
            'default_sales_income_account_id',
            'default_inventory_asset_account_id',
            'default_cogs_account_id',
            'default_cog_account_id',
            'default_sales_tax_payable_account_id',
            'default_cash_receipt_account_id',
            'default_check_receipt_account_id',
            'default_bank_receipt_account_id',
            'default_online_receipt_account_id',
        ]);

        return $fields !== [] && DB::table('tenants')->whereAny($fields, '=', $accountId)->exists();
    }

    // Keep the existing deletion safeguard: these legacy FKs would otherwise
    // null out archived data. They are not operational company defaults.
    private function hasLegacyReference(Account $account): bool
    {
        $accountId = (string) $account->getKey();

        $fields = array_intersect(Schema::getColumnListing('accounting_defaults'), [
            'accounts_receivable_account_id', 'sales_income_account_id', 'inventory_asset_account_id',
            'cogs_account_id', 'sales_tax_payable_account_id',
        ]);

        return $fields !== [] && DB::table('accounting_defaults')->whereAny($fields, '=', $accountId)->exists();
    }
}
