<?php

namespace Modules\Accounting\Http\Requests\JournalEntries;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Accounting\Services\JournalEntries\JournalDistribution;

abstract class WriteJournalEntryRequest extends FormRequest
{
    /** Canonicalize optional sides before computing retry identity or building a distribution. */
    public function command(): array
    {
        $data = $this->validated() + ['referenceNumber' => null, 'note' => null];
        foreach (['journalNumberId', 'fundSourceId', 'org_unit_id'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = strtolower($data[$key]);
            }
        }
        foreach ($data['journalItems'] as $i => $line) {
            $data['journalItems'][$i] = [
                'accountId' => strtolower($line['accountId']),
                'taxId' => isset($line['taxId']) ? strtolower($line['taxId']) : null,
                'description' => $line['description'] ?? null,
                'debit' => JournalDistribution::money($line['debit'] ?? null, "journalItems.$i.debit"),
                'credit' => JournalDistribution::money($line['credit'] ?? null, "journalItems.$i.credit"),
            ];
        }

        return $data;
    }

    /** The command validates the final lines and locks the company setup before writing. */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'type' => ['required', 'in:general,adjusting,closing'],
            'fundSourceId' => ['required', 'uuid'],
            'referenceNumber' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:500'],
            'status' => ['required', 'in:posted,draft'],
            'journalItems' => ['required', 'array', 'list', 'min:2'],
            'journalItems.*' => ['array:accountId,taxId,description,debit,credit'],
            'journalItems.*.accountId' => ['required', 'uuid'],
            'journalItems.*.taxId' => ['nullable', 'uuid'],
            'journalItems.*.description' => ['nullable', 'string', 'max:250'],
            'journalItems.*.debit' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'journalItems.*.credit' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
        ];
    }
}
