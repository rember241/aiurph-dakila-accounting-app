<?php

namespace Modules\Users\Http\Requests\Settings;

use App\Support\BrowserSession;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Validator;
use Modules\Users\Services\Companies\CompanyContextService;
use Modules\Users\Services\Settings\CompanySettingsQueryService;

final class UpdateCompanySettingsRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[0-9+()\-. ]+$/'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $keys = array_keys($this->all());
            if ($this->query->count() || $keys === [] || array_diff($keys, CompanySettingsQueryService::EDITABLE)) {
                $validator->errors()->add('company', 'Send only editable company fields in the request body.');
            }

            $versions = $this->headers->all('X-Company-Version');
            if (count($versions) !== 1 || ! preg_match('/\A[a-f0-9]{64}\z/', (string) $versions[0])) {
                $validator->errors()->add('X-Company-Version', 'Supply the version from the current company settings.');
            }
        }];
    }
}
