<?php

use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\ApiClientController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\InternalCategoryController;
use App\Http\Controllers\Api\ItemUnitController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\V1\ExternalCatalogueController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Public Authentication Endpoints
// Public registration is disabled: accounts are created by administrators via POST /users
Route::post('/login', [AuthController::class, 'login'])->name('login');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);

// Public Product Media & Technical Specification Files
Route::get('/files/{path}', [ProductController::class, 'serveFile'])->where('path', '.*');

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [AuthController::class, 'resetPassword']);
});

// Protected Endpoints - Accessible by Authenticated Users Only
Route::middleware('auth:sanctum')->group(function () {
    // Current User Profile & Logout
    Route::get('/user', function (Request $request) {
        return $request->user();
    });
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/change-password', [AuthController::class, 'changePassword']);
    Route::post('/auth/change-password', [AuthController::class, 'changePassword']);

    // Standard Item Units (ERP UOM)
    Route::get('/item-units', [ItemUnitController::class, 'index']);

    // Dashboard endpoints
    Route::get('/dashboard/stats', [DashboardController::class, 'stats']);

    // Internal Categories endpoints (Institutional Categories)
    Route::get('/internal-categories', [InternalCategoryController::class, 'index']);

    // Categories endpoints
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/categories/search', [CategoryController::class, 'search']);
    Route::get('/categories/roots', [CategoryController::class, 'roots']);
    Route::get('/categories/commodities', [CategoryController::class, 'commodities']);
    Route::get('/categories/{key}/children', [CategoryController::class, 'children']);
    Route::get('/categories/{key}', [CategoryController::class, 'show']);
    Route::post('/categories', [CategoryController::class, 'store']);
    Route::put('/categories/{key}', [CategoryController::class, 'update']);
    Route::delete('/categories/{key}', [CategoryController::class, 'destroy']);

    // Products endpoints
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/next-erp-code', [ProductController::class, 'nextErpCode']);
    Route::get('/products/export', [ProductController::class, 'export']);
    Route::post('/products/validate-naming', [ProductController::class, 'validateNaming']);
    Route::post('/products/import', [ProductController::class, 'import']);
    Route::post('/products/upload-specs-pdf', [ProductController::class, 'uploadSpecsPdf']);
    Route::post('/products/upload-image', [ProductController::class, 'uploadImage']);
    Route::get('/products/{id}/price-history', [ProductController::class, 'priceHistory']);
    Route::get('/products/{id}', [ProductController::class, 'show']);
    Route::post('/products', [ProductController::class, 'store']);
    Route::put('/products/{id}', [ProductController::class, 'update']);
    Route::delete('/products/{id}', [ProductController::class, 'destroy']);

    // User management (administrators only)
    Route::middleware('admin')->group(function () {
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::put('/users/{id}', [UserController::class, 'update']);
        Route::delete('/users/{id}', [UserController::class, 'destroy']);
    });

    // Application & Security Settings
    Route::get('/settings', [SettingController::class, 'index']);
    Route::middleware('admin')->put('/settings', [SettingController::class, 'update']);

    // External System API Key Management (administrators only)
    Route::middleware('admin')->group(function () {
        Route::get('/api-clients', [ApiClientController::class, 'index']);
        Route::post('/api-clients', [ApiClientController::class, 'store']);
        Route::put('/api-clients/{id}', [ApiClientController::class, 'update']);
        Route::post('/api-clients/{id}/rotate', [ApiClientController::class, 'rotate']);
        Route::delete('/api-clients/{id}', [ApiClientController::class, 'destroy']);
    });

    // Activity / Audit Logs
    Route::get('/activity-logs', [ActivityLogController::class, 'index']);
    Route::get('/products/{id}/activity-logs', [ActivityLogController::class, 'productLogs']);
});

// External System Integration REST API (v1)
Route::prefix('v1')->group(function () {
    Route::get('/health', [ExternalCatalogueController::class, 'health']);
    Route::get('/openapi.json', [ExternalCatalogueController::class, 'openapi']);

    Route::middleware('api.client')->group(function () {
        Route::get('/products', [ExternalCatalogueController::class, 'products']);
        Route::get('/products/lookup', [ExternalCatalogueController::class, 'lookupProduct']);
        Route::get('/products/{id}/price-history', [ExternalCatalogueController::class, 'priceHistory'])->whereNumber('id');
        Route::get('/products/{id}', [ExternalCatalogueController::class, 'showProduct'])->whereNumber('id');
        Route::get('/internal-categories', [ExternalCatalogueController::class, 'internalCategories']);
        Route::get('/categories', [ExternalCatalogueController::class, 'categories']);
        Route::get('/categories/{key}', [ExternalCatalogueController::class, 'showCategory'])->whereNumber('key');
        Route::get('/item-units', [ExternalCatalogueController::class, 'itemUnits']);
    });
});
