<?php

namespace Modules\Accounting\Http\Resources\Settings;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Accounting\Http\Requests\Settings\UpdateAccountingDefaultsRequest;
use Modules\Accounting\Models\ChartOfAccounts\Account;

class AccountingDefaultsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Never adopt the old unscoped singleton as a company's accounting policy.
        $keys = array_keys(UpdateAccountingDefaultsRequest::TYPES);
        $ids = array_map(fn ($key) => $this->resource->getAttribute('default_'.$key), $keys);
        $accounts = Account::query()->where('company_id', $this->resource->getKey())
            ->whereIn('id', array_filter($ids))->get(['id', 'code', 'name'])->keyBy('id');
        $data = ['updated_at' => $this->updated_at];
        foreach ($keys as $i => $key) {
            $account = $accounts->get($ids[$i]);
            $data[$key] = $account?->id;
            $data[substr($key, 0, -3)] = $account?->only(['id', 'code', 'name']);
            if ($ids[$i] && ! $account) {
                $data['review_required'][] = $key;
            }
        }

        return $data;
    }
}
