<?php

use Illuminate\Support\Facades\Route;
use Modules\Users\Http\Controllers\Api\AppearanceController;
use Modules\Users\Http\Controllers\Api\CompaniesController;
use Modules\Users\Http\Controllers\Api\RolesController;
use Modules\Users\Http\Controllers\Api\SettingsController;
use Modules\Users\Http\Controllers\Api\TenantsController;
use Modules\Users\Http\Controllers\Api\UsersController;

Route::prefix('v1')->middleware('auth:sanctum')->group(function () {
    Route::patch('me/appearance', AppearanceController::class);
    Route::get('me/onboarding-status', [UsersController::class, 'onboardingStatus']);
    Route::post('me/onboarding/company-setup', [UsersController::class, 'completeCompanySetup']);
    Route::get('company', [CompaniesController::class, 'current']);
    Route::get('companies', [CompaniesController::class, 'index']);
    Route::get('companies/{company}', [CompaniesController::class, 'show']);
    Route::get('tenants', [TenantsController::class, 'index'])->middleware('legacy.tenant.api:/api/v1/companies');
    Route::get('tenants/{tenant}', [TenantsController::class, 'show'])->middleware('legacy.tenant.api:/api/v1/companies');

    Route::middleware(['company.context', 'company.access'])->group(function () {
        Route::get('me/access', [UsersController::class, 'currentAccess']);
        Route::get('settings/company', [SettingsController::class, 'showCompany'])->middleware('company.ability:accounting.read');
        Route::patch('settings/company', [SettingsController::class, 'updateCompany'])->middleware('company.ability:accounting.read');

        Route::get('roles/stats', [RolesController::class, 'stats'])->middleware('company.ability:roles.read');
        Route::get('roles', [RolesController::class, 'index'])->middleware('company.ability:roles.read');
        Route::post('roles', [RolesController::class, 'store'])->middleware('company.ability:roles.create');
        Route::get('roles/{role}', [RolesController::class, 'show'])->middleware('company.ability:roles.read');
        Route::put('roles/{role}', [RolesController::class, 'update'])->middleware('company.ability:roles.write');
        Route::patch('roles/{role}/status', [RolesController::class, 'transition'])->middleware('company.ability:roles.write');
        Route::delete('roles/{role}', [RolesController::class, 'destroy'])->middleware('company.ability:roles.delete');
    });
});
