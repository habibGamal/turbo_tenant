<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Livewire\Features\SupportFileUploads\FilePreviewController;
use Livewire\Livewire;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;

final class AppServiceProvider extends ServiceProvider
{
    /**
     * Middleware for routes served on both central and tenant domains.
     *
     * @var list<string>
     */
    public const TENANT_AWARE_MIDDLEWARE = ['web', 'universal', InitializeTenancyByDomain::class];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Factory::guessFactoryNamesUsing(function (string $modelName) {
            return 'Database\\Factories\\'.class_basename($modelName).'Factory';
        });

        if (config('app.env') !== 'local') {
            URL::forceScheme('https');
        }
        Vite::prefetch(concurrency: 3);

        // Always register the Livewire update route with tenancy middleware. Never gate this on the
        // request host: `php artisan optimize` / `route:cache` runs in the CLI where the host is
        // "localhost" (a central domain), so a host check would cache the route WITHOUT tenancy and
        // tenant Filament logins would fail with 419 (session/CSRF read from the central database).
        // The 'universal' group lets InitializeTenancyByDomain skip central domains (UniversalRoutes).
        Livewire::setUpdateRoute(function ($handle) {
            return Route::post('/livewire/update', $handle)
                ->middleware(self::TENANT_AWARE_MIDDLEWARE);
        });
        FilePreviewController::$middleware = self::TENANT_AWARE_MIDDLEWARE;

        if (request()->isSecure() || request()->header('X-Forwarded-Proto') === 'https') {
            URL::forceScheme('https');
        }

        // Override Sanctum's CSRF cookie route after all service providers boot so tenant subdomains
        // initialize tenancy before starting the session, preventing central/tenant DB session mismatches.
        $this->app->booted(function (): void {
            Route::get('/sanctum/csrf-cookie', function () {
                return response()->noContent()->header('X-CSRF-TOKEN', csrf_token());
            })->middleware(self::TENANT_AWARE_MIDDLEWARE)->name('sanctum.csrf-cookie');
        });
    }
}
