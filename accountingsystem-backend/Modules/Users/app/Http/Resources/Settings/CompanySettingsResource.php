<?php

namespace Modules\Users\Http\Resources\Settings;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Users\Services\Settings\CompanySettingsQueryService;

final class CompanySettingsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return app(CompanySettingsQueryService::class)->profile($request->user(), $this->resource);
    }
}
