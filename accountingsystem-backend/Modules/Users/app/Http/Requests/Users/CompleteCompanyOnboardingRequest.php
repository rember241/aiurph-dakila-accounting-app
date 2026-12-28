<?php

namespace Modules\Users\Http\Requests\Users;

use App\Support\BrowserSession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Validator;
use Modules\Users\Http\Requests\CompanySetupRequest;

final class CompleteCompanyOnboardingRequest extends CompanySetupRequest
{
    public function authorize(): bool
    {
        $declaresPhp = ($this->getInputSource()->all()['ledger_currency'] ?? null) === 'PHP';
        if ($conflict = BrowserSession::actorConflict($this, required: $declaresPhp)) {
            throw new HttpResponseException($conflict);
        }

        return parent::authorize();
    }

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'ledger_currency' => ['sometimes', 'nullable', 'string', 'in:PHP'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->has('ledger_currency')) {
                $validator->errors()->add('ledger_currency', 'Confirm the ledger currency in the setup review body only.');
            }
        }];
    }
}
