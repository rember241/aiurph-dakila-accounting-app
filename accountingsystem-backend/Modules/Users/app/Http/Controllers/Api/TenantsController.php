<?php

namespace Modules\Users\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Users\Http\Requests\Tenants\IndexTenantRequest;
use Modules\Users\Http\Resources\CompanyResource;
use Modules\Users\Services\Tenants\TenantQueryService;

/** Read-only compatibility for clients using the legacy tenant paths. */
final class TenantsController extends Controller
{
    public function __construct(private readonly TenantQueryService $query) {}

    public function index(IndexTenantRequest $request): JsonResponse
    {
        $page = $this->query->paginateVisible($request->user(), $request->validated());

        return response()->json([
            'data' => CompanyResource::collection($page->items()),
            'page' => $page->currentPage(),
            'perPage' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    public function show(string $tenant, IndexTenantRequest $request): JsonResponse
    {
        $company = $this->query->findVisibleOrFail($request->user(), $tenant);

        return response()->json(['data' => new CompanyResource($company)]);
    }
}
