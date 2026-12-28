<?php

namespace Modules\Accounting\Services\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Modules\Accounting\Models\JournalEntries\JournalItem;
use Modules\Accounting\Services\Reconciliation\AccountingDay;

/** Report-only reads. Account IDs come from the company's selected chart. */
final class PostedReportLines
{
    // SQLite has no exact NUMERIC aggregate. Sum integer cents on both engines.
    public const NET_DEBIT_CENTS = "CAST(ROUND(journal_items.amount * 100) AS BIGINT)
        * CASE WHEN journal_items.type = 'debit' THEN 1 ELSE -1 END";

    public static function query(string $companyId, array $ids): Builder
    {
        return JournalItem::query()
            ->join('journal_entries', 'journal_items.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.company_id', $companyId)
            ->where('journal_entries.status', 'posted')
            ->whereIn('journal_items.account_id', $ids)
            ->toBase();
    }

    public static function balances(Builder $query): Collection
    {
        return $query->select('journal_items.account_id')
            ->selectRaw('SUM('.self::NET_DEBIT_CENTS.') AS net_debit_cents')
            ->groupBy('journal_items.account_id')->get()
            ->mapWithKeys(fn ($row) => [$row->account_id => self::fromCents($row->net_debit_cents)]);
    }

    public static function histories(Builder $query): Collection
    {
        $columns = [
            'journal_entries.id', 'journal_entries.entry_date', 'journal_entries.prefix', 'journal_entries.entry_number',
            'journal_items.id as line_id', 'journal_items.account_id', 'journal_items.description',
            'journal_items.type', 'journal_items.amount',
        ];

        return $query->orderBy(AccountingDay::column('journal_entries.entry_date'))->orderBy('journal_entries.created_at')
            ->orderBy('journal_entries.id')->orderBy('journal_items.id')
            ->get($columns)->groupBy('account_id');
    }

    public static function fromCents(int|string|null $amount): string
    {
        return bcdiv((string) ($amount ?? 0), '100', 2);
    }

    public static function decimal(mixed $amount): string
    {
        return is_float($amount) ? number_format($amount, 2, '.', '') : bcadd((string) ($amount ?? 0), '0', 2);
    }

    public static function signed(string $netDebit, bool $debitPositive): string
    {
        return $debitPositive ? $netDebit : bcsub('0', $netDebit, 2);
    }

    public static function running(
        Collection $lines,
        bool $debitPositive,
        string $opening = '0.00',
        bool $numeric = false,
        bool $includeLineId = false,
    ): Collection {
        return $lines->map(function ($line) use (&$opening, $debitPositive, $numeric, $includeLineId) {
            $amount = self::decimal($line->amount);
            $debit = $line->type === 'debit' ? $amount : '0.00';
            $credit = $line->type === 'credit' ? $amount : '0.00';
            $opening = bcadd($opening, self::signed(bcsub($debit, $credit, 2), $debitPositive), 2);

            return [
                'id' => $line->id,
                ...($includeLineId ? ['lineId' => $line->line_id] : []),
                'date' => AccountingDay::stored($line->entry_date),
                'journalNumber' => $line->prefix.'-'.str_pad($line->entry_number, 4, '0', STR_PAD_LEFT),
                'description' => $line->description ?? '',
                'debit' => $numeric ? ReportAmount::wire($debit) : $debit,
                'credit' => $numeric ? ReportAmount::wire($credit) : $credit,
                'balance' => $numeric ? ReportAmount::wire($opening) : $opening,
            ];
        });
    }
}
