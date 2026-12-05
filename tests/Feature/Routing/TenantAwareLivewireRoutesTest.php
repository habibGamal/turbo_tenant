<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Livewire\Features\SupportFileUploads\FilePreviewController;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;

/*
 * Regression for the 419 "Page Expired" on tenant /admin/login.
 *
 * `php artisan optimize` caches routes from the CLI, where the request host is "localhost",
 * one of the central domains. The Livewire update route used to be registered only for
 * non-central hosts, so the route cache held livewire/update WITHOUT tenancy middleware and
 * the tenant login form read its session/CSRF token from the central database.
 *
 * TestCase empties tenancy.central_domains AFTER the app boots, so these tests boot a fresh
 * application exactly like the console kernel does (real config, CLI host) and inspect it.
 */

/**
 * @param  Closure(Application): void  $inspect
 */
function inspectFreshlyBootedConsoleApp(Closure $inspect): void
{
    $testApp = Container::getInstance();
    $previousPreviewMiddleware = FilePreviewController::$middleware;
    FilePreviewController::$middleware = ['web'];

    /** @var Application $app */
    $app = require base_path('bootstrap/app.php');

    try {
        $app->make(Kernel::class)->bootstrap();
        $inspect($app);
    } finally {
        Container::setInstance($testApp);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($testApp);
        FilePreviewController::$middleware = $previousPreviewMiddleware;
    }
}

it('boots the console app on a central host, like artisan optimize does', function (): void {
    inspectFreshlyBootedConsoleApp(function (Application $app): void {
        expect($app['config']->get('tenancy.central_domains'))
            ->toContain($app['request']->getHost());
    });
});

it('registers livewire/update with universal tenancy middleware when booted on a central host', function (): void {
    inspectFreshlyBootedConsoleApp(function (Application $app): void {
        $route = $app->make(Router::class)->getRoutes()->getByName('livewire.update');

        expect($route)->not->toBeNull()
            ->and($route->uri())->toBe('livewire/update')
            ->and($route->gatherMiddleware())
            ->toContain('web', 'universal', InitializeTenancyByDomain::class);
    });
});

it('keeps tenancy middleware on livewire/update in the compiled route cache', function (): void {
    inspectFreshlyBootedConsoleApp(function (Application $app): void {
        $routes = $app->make(Router::class)->getRoutes();
        $routes->getByName('livewire.update')->prepareForSerialization();

        $action = $routes->compile()['attributes']['livewire.update']['action'] ?? null;

        expect($action)->not->toBeNull()
            ->and($action['middleware'])
            ->toContain('web', 'universal', InitializeTenancyByDomain::class);
    });
});

it('serves livewire file previews with universal tenancy middleware when booted on a central host', function (): void {
    inspectFreshlyBootedConsoleApp(function (): void {
        expect(FilePreviewController::$middleware)
            ->toContain('web', 'universal', InitializeTenancyByDomain::class);
    });
});
