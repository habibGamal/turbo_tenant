<?php

declare(strict_types=1);

use App\Core\Plugins\Routing\PluginRoutes;
use App\Plugins\OrderManagement\src\Http\Middleware\VerifyIntegrationToken;
use App\Plugins\PosIntegration\src\Http\Controllers\PosCatalogPushController;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;

// Catalog push from the products-source POS (ADR 0003).
PluginRoutes::tenant('pos-integration')->prefix('api')->group(function () {
    Route::post('/pos-catalog', PosCatalogPushController::class)
        ->middleware([VerifyIntegrationToken::class, 'throttle:60,1'])
        ->name('api.pos-catalog.push')
        ->withoutMiddleware([VerifyCsrfToken::class]);
});
