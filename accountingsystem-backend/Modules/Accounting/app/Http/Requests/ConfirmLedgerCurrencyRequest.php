<?php

namespace Modules\Accounting\Http\Requests;

use App\Support\BrowserSession;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Validator;
use Modules\Users\Services\Companies\CompanyContextService;

final class ConfirmLedgerCurrencyRequest extends FormRequest
{
    public function authorize(CompanyContextService $context): bool
    {
        if (! $context->userHasFullAccess($this->user(), $this->attributes->get('company'))) {
            return false;
        }
        if ($conflict = BrowserSession::actorConflict($this, required: true)) {
            throw new HttpResponseException($conflict);
        }
        if ($this->headers->all('X-Company-ID') !== [$this->attributes->get('company_id')]) {
            throw new HttpResponseException(BrowserSession::companyConflict());
        }

        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'in:PHP'],
            'confirmed' => ['required', 'boolean:strict', 'accepted'],
            'qualified_review' => ['sometimes', 'boolean:strict'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() || array_diff_key($this->all(), $this->rules())) {
                $validator->errors()->add('ledger_currency', 'Send only the currency and attestations in the request body.');
            }
            $versions = $this->headers->all('X-Ledger-Version');
            if (count($versions) !== 1 || ! preg_match('/\A[a-f0-9]{64}\z/', (string) $versions[0])) {
                $validator->errors()->add('X-Ledger-Version', 'Supply the version from the reviewed ledger.');
            }
        }];
    }
}
