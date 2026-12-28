<?php

namespace Modules\Accounting\Models\Taxes;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Accounting\Models\JournalEntries\JournalItem;

class Tax extends Model
{
    use HasUuids, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'company_id',
        'name',
        'rate',
        'status',
        'journal_input_vat',
    ];

    /**
     * Automatically cast 'tax' column into a float
     */
    protected $casts = [
        'rate' => 'float',
        'journal_input_vat' => 'boolean',
    ];

    /** A compatible label can veto a conflicting setup; only the explicit designation enables input VAT. */
    public static function compatibleInputLabel(string $name, string $rate): bool
    {
        return preg_match('/^(?:(?:recoverable )?input vat|vat|(?:input )?value added tax)(?: +(\d{1,3}(?:\.\d{1,2})?) *%)?$/iD', trim($name), $parts) === 1
            && (! isset($parts[1]) || bccomp($parts[1], $rate, 2) === 0);
    }

    /**
     * A single tax rate can be referenced multiple journal entries
     */
    public function journalItems(): HasMany
    {
        return $this->hasMany(JournalItem::class);
    }

    public function hasUsage(): bool
    {
        // Legacy journal links can predate the flag. A rounded-zero tax can
        // also have an invoice snapshot without a corresponding journal row.
        return $this->is_used || $this->journalItems()->exists()
            || (Schema::hasColumn('sales_invoice_lines', 'tax_id')
                && DB::table('sales_invoice_lines')->where('tax_id', $this->getKey())->exists());
    }
}
