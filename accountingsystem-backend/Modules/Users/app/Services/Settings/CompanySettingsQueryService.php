<?php

namespace Modules\Users\Services\Settings;

use App\Models\User;
use Modules\Users\Models\Company;
use Modules\Users\Services\Companies\CompanyContextService;

final class CompanySettingsQueryService
{
    public const EDITABLE = ['name', 'display_name', 'email', 'phone', 'address'];

    public function __construct(private readonly CompanyContextService $context) {}

    /** @return array<string, mixed> */
    public function profile(User $actor, Company $company): array
    {
        return [
            ...$company->only(['id', ...self::EDITABLE, 'timezone']),
            'version' => self::version($company),
            'can_edit' => $this->context->userHasFullAccess($actor, $company),
        ];
    }

    public static function version(Company $company): string
    {
        // A timestamp alone misses concurrent edits within the same second.
        return hash('sha256', json_encode(
            $company->only(['id', ...self::EDITABLE, 'timezone', 'updated_at']),
            JSON_THROW_ON_ERROR
        ));
    }
}
