<?php

namespace Modules\Users\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Onboarding head office only. */
final class OrgUnitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'company_id' => (string) $this->company_id,
            'tenant_id' => (string) $this->company_id,
            'parent_org_unit_id' => null,
            'type' => $this->type,
            'name' => $this->name,
            'code' => $this->code,
            'status' => $this->status,
            'is_root' => (bool) $this->is_root,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
