<?php

namespace Modules\Users\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\ModuleAvailability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Users\Http\Requests\Users\CompleteCompanyOnboardingRequest;
use Modules\Users\Http\Resources\CompanyResource;
use Modules\Users\Http\Resources\OrgUnitResource;
use Modules\Users\Http\Resources\TenantResource;
use Modules\Users\Services\Companies\CompanyContextService;
use Modules\Users\Services\Users\UserOnboardingCommandService;
use Modules\Users\Services\Users\UserOnboardingQueryService;

final class UsersController extends Controller
{
    public function onboardingStatus(Request $request, UserOnboardingQueryService $query): JsonResponse
    {
        return response()->json(['data' => $query->status($request->user())]);
    }

    public function currentAccess(Request $request, CompanyContextService $context): JsonResponse
    {
        $user = $request->user();
        $company = $request->attributes->get('company');

        return response()->json([
            'data' => [
                'company_id' => (string) $company->getKey(),
                'tenant_id' => (string) $company->getKey(),
                'full_access' => $context->userHasFullAccess($user, $company),
                'abilities' => $context->userAbilities($user, $company),
                'disabled_modules' => ModuleAvailability::disabledModules(),
            ],
        ]);
    }

    public function completeCompanySetup(CompleteCompanyOnboardingRequest $request, UserOnboardingCommandService $command): JsonResponse
    {
        $result = $command->completeCompanySetup($request->user(), $request->validated());
        $root = $result['organization']['root_org_unit'];

        return response()->json([
            'data' => [
                'tenant' => new TenantResource($result['tenant']),
                'company' => new CompanyResource($result['tenant']),
                'organization' => ['root_org_unit' => $root === null ? null : new OrgUnitResource($root)],
                'fiscal_year' => $result['fiscal_year'],
                'accounts_setup' => $result['accounts_setup'],
            ],
            'message' => 'Company setup completed',
        ], 201);
    }
}
