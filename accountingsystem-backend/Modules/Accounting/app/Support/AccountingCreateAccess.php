<?php

namespace Modules\Accounting\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Modules\Users\Models\Tenant;
use Modules\Users\Services\Tenants\TenantRequestContextService;

/** A create that also posts or changes the current calendar needs both grants at once. */
final readonly class AccountingCreateAccess
{
    public function __construct(private TenantRequestContextService $access) {}

    public function allows(Request $request, string $create, string ...$writes): bool
    {
        $user = $request->user();
        $company = $request->attributes->get('company') ?? $request->attributes->get('tenant');
        if (! $user instanceof User || ! $company instanceof Tenant) {
            return false;
        }
        if ($this->access->userHasFullAccess($user, $company)) {
            return true;
        }

        $grants = $this->access->userAbilities($user, $company);

        return in_array($create, $grants, true) && array_intersect($writes, $grants) !== [];
    }
}
