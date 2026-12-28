<?php

namespace Modules\Accounting\Services\JournalEntries;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\Taxes\Tax;
use Modules\Accounting\Services\Reconciliation\InputVatAccounts;

/** Build the same explicit debit and credit lines that will actually be stored. */
final class JournalDistribution
{
    private const MAX = '999999999999.99';

    public static function money(mixed $value, string $field): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }
        // The default PHP string cast can drop cents at the upper end of decimal(14,2).
        $amount = is_float($value) && is_finite($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value;
        if ((! is_string($amount) && ! is_int($amount))
            || ! preg_match('/^(?:\d+(?:\.\d{0,2})?|\.\d{1,2})$/D', (string) $amount)
            || bccomp((string) $amount, self::MAX, 2) > 0) {
            throw ValidationException::withMessages([$field => 'Enter a non-negative amount up to 999,999,999,999.99 with at most two decimal places.']);
        }

        return bcadd((string) $amount, '0', 2);
    }

    /**
     * Called inside the journal transaction. Only tax-tagged manual rows
     * cause input VAT expansion.
     *
     * @return array{lines:list<array>,amount:string}
     */
    public function prepare(string $company, array $rows, string $journalType = 'general'): array
    {
        if (count($rows) < 2) {
            throw ValidationException::withMessages(['journalItems' => 'A journal needs at least two lines.']);
        }
        $lines = [];
        foreach ($rows as $i => $row) {
            $debit = self::money($row['debit'] ?? null, "journalItems.$i.debit");
            $credit = self::money($row['credit'] ?? null, "journalItems.$i.credit");
            if (($debit === '0.00') === ($credit === '0.00')) {
                throw ValidationException::withMessages(["journalItems.$i.debit" => 'Enter exactly one positive debit or credit.']);
            }
            $lines[] = [
                'account_id' => strtolower($row['accountId']),
                'tax_id' => ! empty($row['taxId']) ? strtolower($row['taxId']) : null,
                'description' => $row['description'] ?? null,
                'type' => $debit === '0.00' ? 'credit' : 'debit',
                'amount' => $debit === '0.00' ? $credit : $debit,
                'is_generated_input_vat' => false,
            ];
        }

        $generated = null;
        $ids = collect($lines)->pluck('tax_id')->filter()->unique();
        if ($ids->isNotEmpty()) {
            // Only is_used changes; existing FK readers can retain key-share locks.
            $lock = (new Tax)->getConnection()->getDriverName() === 'pgsql' ? 'for no key update' : true;
            $taxes = Tax::query()->where('company_id', $company)->where('status', 'active')
                ->whereIn('id', $ids)->orderBy('id')->lock($lock)->get()->keyBy('id');
            foreach ($lines as $i => $line) {
                if ($line['tax_id'] && ! $taxes->has($line['tax_id'])) {
                    throw ValidationException::withMessages(["journalItems.$i.taxId" => 'Choose an active tax from this company.']);
                }
            }
            if ($generated = $this->vatLine($company, $lines, $taxes)) {
                $lines[] = $generated;
            }
            Tax::query()->where('company_id', $company)->whereIn('id', $ids)->where('is_used', false)->update(['is_used' => true]);
        }

        // Discover the VAT candidate without a row lock. Taking it first can
        // deadlock with maintenance holding a lower account in the same set.
        $accounts = Account::query()->forCompany($company)
            ->whereIn('id', array_unique(array_column($lines, 'account_id')))
            ->where('is_posting', true)->where('status', 'active')
            ->orderBy('id')->sharedLock()->get()->keyBy('id');
        if ($generated && $this->vatAccount($company) !== $generated['account_id']) {
            throw ValidationException::withMessages(['journalItems' => 'Input VAT setup changed. Review the journal before retrying.']);
        }
        $totals = ['debit' => '0.00', 'credit' => '0.00'];
        foreach ($lines as $i => $line) {
            $account = $accounts->get($line['account_id']);
            if (! $account || ($line['is_generated_input_vat'] && $account->type !== 'asset')) {
                throw ValidationException::withMessages(["journalItems.$i.accountId" => 'Choose an active posting account from this company.']);
            }
            if ($journalType === 'closing' && ! in_array($account->type, ['revenue', 'expense', 'equity'], true)) {
                throw ValidationException::withMessages(["journalItems.$i.accountId" => 'Closing journals can only transfer earnings between revenue, expense and equity accounts.']);
            }
            if ($line['tax_id'] && ($account->type !== 'expense' || $account->is_contra || $account->normal_balance !== 'debit')) {
                throw ValidationException::withMessages(["journalItems.$i.taxId" => 'Generated input VAT requires a debit to an expense account.']);
            }
            $type = $line['type'];
            $totals[$type] = bcadd($totals[$type], $line['amount'], 2);
        }
        if ($totals['debit'] !== $totals['credit']) {
            throw ValidationException::withMessages(['journalItems' => 'Debits and credits must match after tax.']);
        }

        return ['lines' => $lines, 'amount' => self::money($totals['debit'], 'journalItems')];
    }

    /** Recompute a draft under lock and refuse to silently replace a stale tax or header amount. */
    public function verifyDraft(JournalEntry $draft): void
    {
        $items = $draft->journalItems()->orderBy('id')->lockForUpdate()->get();
        $draft->setRelation('journalItems', $items);
        $rows = $items->reject->is_generated_input_vat->map(fn ($line) => [
            'accountId' => $line->account_id, 'taxId' => $line->tax_id, $line->type => $line->amount,
        ])->values()->all();
        $expected = $this->prepare($draft->company_id, $rows, $draft->type);
        $generated = static fn (Collection $all) => $all->where('is_generated_input_vat', true)
            ->map(fn ($item) => [$item['account_id'], $item['tax_id'], $item['type'], self::money($item['amount'], 'journalItems')])
            ->sort()->values()->all();
        if ($expected['amount'] !== self::money($draft->getRawOriginal('amount'), 'journalItems')
            || $generated($items) !== $generated(collect($expected['lines']))) {
            throw ValidationException::withMessages(['journalItems' => 'The draft total or generated VAT has changed. Review and save the draft before posting.']);
        }
    }

    private function vatLine(string $company, array $lines, Collection $taxes): ?array
    {
        $total = '0.00';
        $names = [];
        foreach ($lines as $i => $line) {
            if (! $line['tax_id']) {
                continue;
            }
            $tax = $taxes->get($line['tax_id']);
            $rate = (string) $tax->getRawOriginal('rate');
            if ($line['type'] !== 'debit' || ! $tax->journal_input_vat || ! preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', $rate)
                || bccomp($rate, '0', 2) <= 0 || bccomp($rate, '100', 2) > 0 || ! Tax::compatibleInputLabel($tax->name, $rate)) {
                throw ValidationException::withMessages(["journalItems.$i.taxId" => 'Choose a designated recoverable input VAT rate on an expense debit.']);
            }
            // Two decimal inputs, divided by 100: retain all six places, then round half up per line.
            $vat = bcadd(bcdiv(bcmul($line['amount'], $rate, 4), '100', 6), '0.005', 2);
            if ($vat === '0.00') {
                continue;
            }
            $total = bcadd($total, $vat, 2);
            $names[$tax->id] = $tax->name;
        }

        return ! $names ? null : [
            'account_id' => $this->vatAccount($company), 'tax_id' => null, 'type' => 'debit',
            'amount' => $total, 'is_generated_input_vat' => true,
            'description' => Str::substr('Input VAT - '.implode(', ', $names), 0, 250),
        ];
    }

    private function vatAccount(string $company): string
    {
        $ids = InputVatAccounts::eligible($company)->orderBy('a.id')->limit(2)->pluck('a.id');
        if ($ids->count() !== 1) {
            throw ValidationException::withMessages(['journalItems' => 'Set up one active, correctly classified Input VAT account before using tax.']);
        }

        return $ids->first();
    }
}
