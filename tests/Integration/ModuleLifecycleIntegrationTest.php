<?php

declare(strict_types=1);

use Larapix\Core\Application\Application;
use Larapix\Core\Application\LifecycleException;
use Larapix\Core\Application\LifecycleStage;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\Router;
use Larapix\Core\Module\ModuleManager;
use Larapix\Core\Module\ModuleManifest;
use Tests\Fixtures\BaseTestProvider;
use Tests\Fixtures\DisabledTestProvider;
use Tests\Fixtures\FeatureTestProvider;
use Tests\Fixtures\LifecycleTracker;

it('registers and boots modules in topological dependency order, loads module config/routes, and ignores disabled modules', function (): void {
    LifecycleTracker::$events = [];

    $temp = sys_get_temp_dir() . '/larapix-mod-int-' . bin2hex(random_bytes(4));
    mkdir($temp, 0777, true);

    try {
        file_put_contents($temp . '/feature-config.php', "<?php return ['limit' => 25];");
        file_put_contents($temp . '/feature-routes.php', <<<'PHP'
<?php
declare(strict_types=1);
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\Router;
return static function (Router $router): void {
    $router->get('/api/v1/feature-ping', static fn() => ApiResponse::success(['pong' => true]));
};
PHP);
        file_put_contents($temp . '/disabled-routes.php', <<<'PHP'
<?php
declare(strict_types=1);
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\Router;
return static function (Router $router): void {
    $router->get('/api/v1/disabled-ping', static fn() => ApiResponse::success(['disabled' => true]));
};
PHP);

        $app = (new Application(dirname(__DIR__, 2)))
            ->withoutEnvLoading()
            ->withModules([
                new ModuleManifest(
                    name: 'feature',
                    version: '1.0.0',
                    enabled: true,
                    dependencies: ['base'],
                    providers: [FeatureTestProvider::class],
                    routes: $temp . '/feature-routes.php',
                    config: $temp . '/feature-config.php',
                    basePath: $temp,
                ),
                new ModuleManifest(
                    name: 'base',
                    version: '1.0.0',
                    enabled: true,
                    dependencies: ['core'],
                    providers: [BaseTestProvider::class],
                    routes: null,
                    config: null,
                    basePath: $temp,
                ),
                new ModuleManifest(
                    name: 'disabled-mod',
                    version: '1.0.0',
                    enabled: false,
                    dependencies: [],
                    providers: [DisabledTestProvider::class],
                    routes: $temp . '/disabled-routes.php',
                    config: null,
                    basePath: $temp,
                ),
            ]);

        $app->boot(RuntimeMode::Http);

        expect(LifecycleTracker::$events)->toBe([
            'provider:register:base',
            'provider:register:feature',
            'provider:boot:base',
            'provider:boot:feature',
        ])
            ->and($app->container()->make('mod.feature.value'))->toBe('from-base+feature')
            ->and($app->container()->bound('mod.disabled.value'))->toBeFalse()
            ->and($app->config()->int('modules.feature.limit'))->toBe(25);

        $kernel = $app->container()->make(HttpKernel::class);

        $featureReq = Request::create('/api/v1/feature-ping', 'GET');
        $featureRes = $kernel->handle($featureReq);
        $kernel->terminate($featureReq, $featureRes);
        expect($featureRes->getStatusCode())->toBe(200);

        $disabledReq = Request::create('/api/v1/disabled-ping', 'GET');
        $disabledRes = $kernel->handle($disabledReq);
        $kernel->terminate($disabledReq, $disabledRes);
        expect($disabledRes->getStatusCode())->toBe(404);
    } finally {
        array_map('unlink', glob($temp . '/*.php') ?: []);
        rmdir($temp);
    }
});

it('boots the Health module from bootstrap/modules.php and skips HTTP route loading in Console mode', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Console);

    $registry = $app->container()->make(ModuleManager::class);
    $router = $app->container()->make(Router::class);

    expect($registry->isEnabled('health'))->toBeTrue()
        ->and($router->listRoutes())->toBe([]);
});

it('fails fast during DependencyValidation when a module depends on a disabled optional extension', function (): void {
    $app = (new Application(dirname(__DIR__, 2)))
        ->withoutEnvLoading()
        ->withModules([
            new ModuleManifest(
                name: 'realtime',
                version: '1.0.0',
                enabled: true,
                dependencies: ['redis'],
                providers: [],
                routes: null,
                config: null,
                basePath: '/tmp',
            ),
        ]);

    try {
        $app->boot(RuntimeMode::Http);
        test()->fail('Expected LifecycleException for missing extension dependency.');
    } catch (LifecycleException $exception) {
        expect($exception->stage())->toBe(LifecycleStage::DependencyValidation)
            ->and($exception->getMessage())->toContain('depends on "redis"');
    }
});

it('validates scheduler module requirements for the target runtime', function (RuntimeMode $mode): void {
    $app = (new Application(dirname(__DIR__, 2)))->withoutEnvLoading()
        ->withExtensions([Larapix\Extensions\Scheduler\SchedulerExtension::class])
        ->withFeatureOverrides(['scheduler' => ['enabled' => true]])
        ->withModules([new ModuleManifest('reports', '1', true, ['scheduler'], [], null, null, __DIR__)]);
    if ($mode === RuntimeMode::Http) {
        expect(fn() => $app->boot($mode))->toThrow(LifecycleException::class, 'scheduler');
    } else {
        $app->boot($mode);
        expect($app->extensions()->isActive('scheduler'))->toBeTrue();
    }
})->with([RuntimeMode::Http, RuntimeMode::Console, RuntimeMode::Scheduler]);

it('validates the HTTP capability set when console optimize discovers fresh modules', function (): void {
    $app = (new Application(dirname(__DIR__, 2)))->withoutEnvLoading()
        ->withExtensions([Larapix\Extensions\Scheduler\SchedulerExtension::class])
        ->withFeatureOverrides(['scheduler' => ['enabled' => true]])
        ->withModules([new ModuleManifest('reports', '1', true, ['scheduler'], [], null, null, __DIR__)]);
    $app->boot(RuntimeMode::Console);
    expect(fn() => $app->discoverFreshModules(new Larapix\Core\Application\ConfigRepository()))
        ->toThrow(Larapix\Core\Module\ModuleException::class, 'scheduler');
});

it('serves the Health-only manifest and omits Auth routes and commands', function (): void {
    $root = dirname(__DIR__, 2);
    $app = (new Application($root))->withoutEnvLoading()
        ->withProviders(require $root . '/bootstrap/providers.php')
        ->withModules([$root . '/app/Modules/Health/module.php']);
    $app->boot(RuntimeMode::Http);
    $kernel = $app->container()->make(HttpKernel::class);
    foreach (['/api/v1/health' => 200, '/api/v1/auth/me' => 404] as $uri => $status) {
        $request = Request::create($uri);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        expect($response->getStatusCode())->toBe($status);
    }
    expect((new Larapix\Core\Console\ConsoleKernel($app))->symfony()->has('auth:create-admin'))->toBeFalse();
});
