<?php

namespace Modules\Accounting\Models\JournalEntries;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Database\Factories\JournalEntryFactory;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Accounting\Services\Reconciliation\JournalAmount;
use Modules\Users\Models\Company;
use Modules\Users\Models\OrgUnit;

class JournalEntry extends Model
{
    /** @use HasFactory<JournalEntryFactory> */
    use HasFactory, HasUuids;

    protected static function newFactory()
    {
        return JournalEntryFactory::new();
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<string>
     */
    protected $fillable = [
        'company_id',
        'org_unit_id',
        'entry_date',
        'prefix',
        'entry_number',
        'fund_source_id',
        'reference_number',
        'type',
        'status',
        'notes',
        'amount',
    ];

    protected $casts = [
        'amount' => 'float',
        'entry_date' => 'date:Y-m-d',
    ];

    public function postingDay(): ?string
    {
        return AccountingDay::stored($this->attributes['entry_date'] ?? null);
    }

    public function requirePostingDay(): string
    {
        return $this->postingDay() ?? throw ValidationException::withMessages([
            'date' => 'Review the original journal date before making changes.',
        ]);
    }

    /** Mirror JournalAmount::invalid() using the already loaded or locked distribution. */
    public function needsAmountReview(): bool
    {
        $header = JournalAmount::stored($this->getRawOriginal('amount'));
        if ($header === null) {
            return true;
        }
        if ($this->status === 'posted') {
            // Register reads already include company-scoped accounts. Commands
            // load them in one query after locking the complete distribution.
            $this->journalItems->loadMissing(['account' => fn ($q) => $q->where('company_id', $this->company_id)]);
        }
        $totals = ['debit' => '0.00', 'credit' => '0.00'];
        foreach ($this->journalItems as $item) {
            $amount = JournalAmount::stored($item->getRawOriginal('amount'));
            if ($amount === null || ! isset($totals[$item->type])
                || ($this->status === 'posted' && $item->account?->company_id !== $this->company_id)) {
                return true;
            }
            $totals[$item->type] = bcadd($totals[$item->type], $amount, 2);
        }

        return $this->status === 'posted' && ($totals['debit'] !== $header || $totals['credit'] !== $header);
    }

    public function requireValidAmounts(): void
    {
        if ($this->needsAmountReview()) {
            throw ValidationException::withMessages([
                'amount' => 'Review the original journal amounts before making changes.',
            ]);
        }
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function orgUnit(): BelongsTo
    {
        return $this->belongsTo(OrgUnit::class, 'org_unit_id');
    }

    /**
     * A journal entry can have many journal items
     */
    public function journalItems(): HasMany
    {
        return $this->hasMany(JournalItem::class, 'journal_entry_id');
    }

    /**
     * A journal entry can only reference a single fund source
     */
    public function fundSource(): BelongsTo
    {
        return $this->belongsTo(FundSource::class)->withTrashed();
    }

    public function scopeForCompany(Builder $query, string $companyId): Builder
    {
        return $query->where('company_id', $companyId);
    }
}
