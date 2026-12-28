<?php

namespace Modules\Users\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Users\Http\Requests\Settings\UpdateCompanySettingsRequest;
use Modules\Users\Http\Resources\Settings\CompanySettingsResource;
use Modules\Users\Services\Settings\CompanySettingsCommandService;

final class SettingsController extends Controller
{
    public function showCompany(Request $request): CompanySettingsResource
    {
        return new CompanySettingsResource($request->attributes->get('company'));
    }

    public function updateCompany(UpdateCompanySettingsRequest $request, CompanySettingsCommandService $command): CompanySettingsResource
    {
        return new CompanySettingsResource($command->update(
            $request->user(),
            $request->attributes->get('company_id'),
            $request->header('X-Company-Version'),
            $request->validated(),
        ));
    }
}
