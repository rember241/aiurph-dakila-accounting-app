<?php

namespace Modules\Accounting\Services\JournalEntries;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Existing source links are evidence, never an instruction to change the original document. */
final class JournalSourceLinks
{
    private const LEGACY_LINKS = [
        'cheque_disbursements' => ['journal_entry_id', 'reversal_journal_entry_id'],
        'sales_invoices' => ['journal_entry_id', 'reversal_journal_entry_id'],
        'sales_invoice_payments' => ['journal_entry_id', 'reversal_journal_entry_id'],
        'expenses' => ['journal_entry_id', 'payment_journal_entry_id'],
        'expense_settlements' => ['journal_entry_id', 'reversal_journal_entry_id'],
        'purchase_receipts' => ['journal_entry_id', 'reversal_journal_entry_id'],
    ];

    /** @return array<string, true> Linked IDs within one page or one locked command target. */
    public static function linked(string $company, array $ids): array
    {
        if (! $ids) {
            return [];
        }

        $links = null;
        foreach (self::LEGACY_LINKS as $table => $fields) {
            // The catalog returns [] for a missing table. Older installations
            // can also predate reversal links, so check each column separately.
            $columns = Schema::getColumnListing($table);
            if (! in_array('company_id', $columns, true)) {
                continue;
            }
            foreach (array_intersect($fields, $columns) as $field) {
                $source = DB::table($table)->where('company_id', $company)
                    ->whereIn($field, $ids)->select("$field as entry_id");
                $links = $links ? $links->unionAll($source) : $source;
            }
        }

        return $links ? array_fill_keys($links->pluck('entry_id')->all(), true) : [];
    }
}
