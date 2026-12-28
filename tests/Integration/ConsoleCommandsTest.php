<?php

declare(strict_types=1);

use Larapix\Core\Application\Application;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Console\ConsoleKernel;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

function createConsoleKernel(?Application $app = null): ConsoleKernel
{
    if ($app === null) {
        /** @var Application $app */
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $app->withoutEnvLoading()->boot(RuntimeMode::Console);
    }

    return new ConsoleKernel($app);
}

function removeDirRecursive(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $dir . '/' . $item;

        if (is_dir($path)) {
            removeDirRecursive($path);
        } else {
            unlink($path);
        }
    }

    rmdir($dir);
}

it('lists routes, modules, and extensions cleanly without requiring a database connection', function (): void {
    $kernel = createConsoleKernel();
    $console = $kernel->symfony();

    // route:list
    $routeTester = new CommandTester($console->find('route:list'));
    expect($routeTester->execute([]))->toBe(Command::SUCCESS)
        ->and($routeTester->getDisplay())->toContain('/api/v1/health')
        ->and($routeTester->getDisplay())->toContain('/api/v1/auth/login')
        ->and($routeTester->getDisplay())->toContain('/api/v1/auth/refresh')
        ->and($routeTester->getDisplay())->toContain('/api/v1/auth/roles')
        ->and($routeTester->getDisplay())->toContain('/api/v1/users/{id}');

    // module:list
    $moduleTester = new CommandTester($console->find('module:list'));
    expect($moduleTester->execute([]))->toBe(Command::SUCCESS)
        ->and($moduleTester->getDisplay())->toContain('health')
        ->and($moduleTester->getDisplay())->toContain('auth')
        ->and($moduleTester->getDisplay())->toContain('user');

    // extension:list
    $extTester = new CommandTester($console->find('extension:list'));
    expect($extTester->execute([]))->toBe(Command::SUCCESS)
        ->and($extTester->getDisplay())->toContain('scheduler')
        ->and($extTester->getDisplay())->toContain('filesystem')
        ->and($extTester->getDisplay())->toContain('disabled');
});

it('compiles and clears configuration and module caches via optimize and cache:clear', function (): void {
    $temp = sys_get_temp_dir() . '/larapix-cli-opt-' . bin2hex(random_bytes(4));
    mkdir($temp . '/config', 0777, true);
    mkdir($temp . '/storage/cache', 0777, true);
    file_put_contents($temp . '/config/app.php', "<?php return ['name' => 'OptTest', 'env' => 'testing', 'debug' => false, 'timezone' => 'UTC'];");
    file_put_contents($temp . '/storage/cache/.gitkeep', '');
    file_put_contents($temp . '/storage/cache/item.cache', 'cached');

    try {
        $app = (new Application($temp))->withoutEnvLoading();
        $app->boot(RuntimeMode::Console);
        $console = createConsoleKernel($app)->symfony();

        $optTester = new CommandTester($console->find('optimize'));
        expect($optTester->execute([]))->toBe(Command::SUCCESS)
            ->and(is_file($temp . '/storage/framework/cache/config.php'))->toBeTrue()
            ->and(is_file($temp . '/storage/framework/cache/modules.php'))->toBeTrue()
            ->and(is_file($temp . '/storage/framework/cache/routes.php'))->toBeTrue();

        $clearTester = new CommandTester($console->find('cache:clear'));
        expect($clearTester->execute([]))->toBe(Command::SUCCESS)
            ->and(is_file($temp . '/storage/framework/cache/config.php'))->toBeFalse()
            ->and(is_file($temp . '/storage/framework/cache/modules.php'))->toBeFalse()
            ->and(is_file($temp . '/storage/framework/cache/routes.php'))->toBeFalse()
            ->and(is_file($temp . '/storage/cache/item.cache'))->toBeFalse()
            ->and(is_file($temp . '/storage/cache/.gitkeep'))->toBeTrue();
    } finally {
        removeDirRecursive($temp);
    }
});

it('re-compiles fresh config, modules, and routes when optimize runs repeatedly without cache:clear and honors LARAPIX_CACHE_PATH', function (): void {
    $temp = sys_get_temp_dir() . '/larapix-cli-reopt-' . bin2hex(random_bytes(4));
    $customCache = $temp . '/release-cache';
    mkdir($temp . '/config', 0777, true);
    mkdir($temp . '/app/Modules/Alpha/Http', 0777, true);
    file_put_contents($temp . '/config/app.php', "<?php return ['name' => 'ReleaseA', 'env' => 'testing', 'debug' => false, 'timezone' => 'UTC'];");
    file_put_contents($temp . '/config/modules.php', "<?php return ['auto_discover' => true, 'paths' => ['app/Modules'], 'discover_composer_packages' => false, 'cache_path' => null];");

    file_put_contents($temp . '/app/Modules/Alpha/Http/AlphaController.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace TempReopt\Alpha;
use Larapix\Core\Http\ApiResponse;
use Symfony\Component\HttpFoundation\Response;
final class AlphaController {
    public function __invoke(): Response { return ApiResponse::success(['mod' => 'alpha']); }
}
PHP);
    require_once $temp . '/app/Modules/Alpha/Http/AlphaController.php';
    file_put_contents($temp . '/app/Modules/Alpha/routes.php', <<<'PHP'
<?php
declare(strict_types=1);
use Larapix\Core\Http\Router;
use TempReopt\Alpha\AlphaController;
return static function (Router $router): void {
    $router->get('/api/v1/alpha', AlphaController::class);
};
PHP);
    file_put_contents($temp . '/app/Modules/Alpha/module.php', "<?php return ['name' => 'alpha', 'routes' => __DIR__ . '/routes.php'];");

    $previousCachePath = getenv('LARAPIX_CACHE_PATH');
    putenv('LARAPIX_CACHE_PATH=' . $customCache);
    $_ENV['LARAPIX_CACHE_PATH'] = $customCache;
    $_SERVER['LARAPIX_CACHE_PATH'] = $customCache;

    try {
        // Release A: initial optimize writes into LARAPIX_CACHE_PATH
        $appA = (new Application($temp))->withoutEnvLoading();
        $appA->boot(RuntimeMode::Console);
        expect((new CommandTester(createConsoleKernel($appA)->symfony()->find('optimize')))->execute([]))->toBe(Command::SUCCESS)
            ->and(is_file($customCache . '/config.php'))->toBeTrue()
            ->and(is_file($customCache . '/modules.php'))->toBeTrue()
            ->and(is_file($customCache . '/routes.php'))->toBeTrue()
            ->and(is_file($temp . '/storage/framework/cache/config.php'))->toBeFalse();

        // Release B: update config + add new module Invoice WITHOUT running cache:clear
        file_put_contents($temp . '/config/app.php', "<?php return ['name' => 'ReleaseB', 'env' => 'testing', 'debug' => false, 'timezone' => 'UTC'];");
        mkdir($temp . '/app/Modules/Invoice/Http', 0777, true);
        file_put_contents($temp . '/app/Modules/Invoice/Http/InvoiceController.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace TempReopt\Invoice;
use Larapix\Core\Http\ApiResponse;
use Symfony\Component\HttpFoundation\Response;
final class InvoiceController {
    public function __invoke(): Response { return ApiResponse::success(['mod' => 'invoice']); }
}
PHP);
        require_once $temp . '/app/Modules/Invoice/Http/InvoiceController.php';
        file_put_contents($temp . '/app/Modules/Invoice/routes.php', <<<'PHP'
<?php
declare(strict_types=1);
use Larapix\Core\Http\Router;
use TempReopt\Invoice\InvoiceController;
return static function (Router $router): void {
    $router->get('/api/v1/invoice', InvoiceController::class);
};
PHP);
        file_put_contents($temp . '/app/Modules/Invoice/module.php', "<?php return ['name' => 'invoice', 'routes' => __DIR__ . '/routes.php'];");

        // Second optimize boots against stale ReleaseA caches, yet MUST export fresh ReleaseB + Invoice
        $appB = (new Application($temp))->withoutEnvLoading();
        $appB->boot(RuntimeMode::Console);
        expect((new CommandTester(createConsoleKernel($appB)->symfony()->find('optimize')))->execute([]))->toBe(Command::SUCCESS);

        // Fresh HTTP app reads updated caches and serves ReleaseB + new Invoice endpoint
        $httpApp = (new Application($temp))->withoutEnvLoading();
        $httpApp->boot(RuntimeMode::Http);
        $kernel = $httpApp->container()->make(\Larapix\Core\Http\HttpKernel::class);
        $res = $kernel->handle(\Larapix\Core\Http\Request::create('/api/v1/invoice', 'GET'));
        $body = json_decode((string) $res->getContent(), true, 512, JSON_THROW_ON_ERROR);

        expect($httpApp->config()->string('app.name'))->toBe('ReleaseB')
            ->and($res->getStatusCode())->toBe(200)
            ->and($body['data']['mod'])->toBe('invoice');

        // cache:clear removes artifacts inside LARAPIX_CACHE_PATH
        $clearApp = (new Application($temp))->withoutEnvLoading();
        $clearApp->boot(RuntimeMode::Console);
        expect((new CommandTester(createConsoleKernel($clearApp)->symfony()->find('cache:clear')))->execute([]))->toBe(Command::SUCCESS)
            ->and(is_file($customCache . '/config.php'))->toBeFalse()
            ->and(is_file($customCache . '/modules.php'))->toBeFalse()
            ->and(is_file($customCache . '/routes.php'))->toBeFalse();
    } finally {
        if ($previousCachePath === false) {
            putenv('LARAPIX_CACHE_PATH');
            unset($_ENV['LARAPIX_CACHE_PATH'], $_SERVER['LARAPIX_CACHE_PATH']);
        } else {
            putenv('LARAPIX_CACHE_PATH=' . $previousCachePath);
            $_ENV['LARAPIX_CACHE_PATH'] = $previousCachePath;
            $_SERVER['LARAPIX_CACHE_PATH'] = $previousCachePath;
        }

        removeDirRecursive($temp);
    }
});

it('generates minimal 3-file modules by default and honors flat vs --layered module layouts across all generators', function (): void {
    $temp = sys_get_temp_dir() . '/larapix-cli-gen-' . bin2hex(random_bytes(4));
    mkdir($temp . '/config', 0777, true);
    mkdir($temp . '/bootstrap', 0777, true);
    file_put_contents($temp . '/config/app.php', "<?php return ['name' => 'GenTest', 'env' => 'testing', 'debug' => false, 'timezone' => 'UTC'];");
    file_put_contents($temp . '/bootstrap/modules.php', "<?php\n\n\$basePath = dirname(__DIR__);\n\nreturn [\n];\n");

    try {
        $app = (new Application($temp))->withoutEnvLoading();
        $app->boot(RuntimeMode::Console);
        $console = createConsoleKernel($app)->symfony();

        // 1. Default minimal 3-file module + flat layout-aware generators
        expect((new CommandTester($console->find('make:module')))->execute(['name' => 'Order', '--register' => true]))->toBe(Command::SUCCESS);
        $flatRepoTester = new CommandTester($console->find('make:repository'));
        expect($flatRepoTester->execute(['name' => 'Order', '--module' => 'Order']))->toBe(Command::SUCCESS)
            ->and($flatRepoTester->getDisplay())->toContain('inject EloquentOrderRepository directly');
        expect((new CommandTester($console->find('make:controller')))->execute(['name' => 'InvoiceController', '--module' => 'Order']))->toBe(Command::SUCCESS);
        expect((new CommandTester($console->find('make:service')))->execute(['name' => 'OrderCalculatorService', '--module' => 'Order']))->toBe(Command::SUCCESS);
        expect((new CommandTester($console->find('make:request')))->execute(['name' => 'StoreOrderRequest', '--module' => 'Order']))->toBe(Command::SUCCESS);
        expect((new CommandTester($console->find('make:migration')))->execute(['name' => 'create_orders_table']))->toBe(Command::SUCCESS);

        // Duplicate module without --force fails cleanly
        expect((new CommandTester($console->find('make:module')))->execute(['name' => 'Order']))->toBe(Command::FAILURE);

        // 2. Opt-in --layered 6-file scaffold + legacy layout-aware generators
        expect((new CommandTester($console->find('make:module')))->execute(['name' => 'Catalog', '--layered' => true]))->toBe(Command::SUCCESS);
        $layeredRepoTester = new CommandTester($console->find('make:repository'));
        expect($layeredRepoTester->execute(['name' => 'Catalog', '--module' => 'Catalog']))->toBe(Command::SUCCESS)
            ->and($layeredRepoTester->getDisplay())->toContain('CatalogServiceProvider');
        expect((new CommandTester($console->find('make:controller')))->execute(['name' => 'CategoryController', '--module' => 'Catalog']))->toBe(Command::SUCCESS);
        expect((new CommandTester($console->find('make:service')))->execute(['name' => 'CatalogPricingService', '--module' => 'Catalog']))->toBe(Command::SUCCESS);
        expect((new CommandTester($console->find('make:request')))->execute(['name' => 'StoreCatalogRequest', '--module' => 'Catalog']))->toBe(Command::SUCCESS);

        // 3. Mixed module containing both Domain/Contracts and Persistence (e.g. flattened User layout)
        mkdir($temp . '/app/Modules/Account/Domain/Contracts', 0777, true);
        mkdir($temp . '/app/Modules/Account/Persistence', 0777, true);
        mkdir($temp . '/app/Modules/Account/Http', 0777, true);

        expect((new CommandTester($console->find('make:repository')))->execute(['name' => 'Account', '--module' => 'Account']))->toBe(Command::SUCCESS);
        expect((new CommandTester($console->find('make:controller')))->execute(['name' => 'AccountController', '--module' => 'Account']))->toBe(Command::SUCCESS);
        expect((new CommandTester($console->find('make:request')))->execute(['name' => 'StoreAccountRequest', '--module' => 'Account']))->toBe(Command::SUCCESS);
        expect((new CommandTester($console->find('make:service')))->execute(['name' => 'AccountService', '--module' => 'Account']))->toBe(Command::SUCCESS);

        expect(is_dir($temp . '/app/Modules/Account/Infrastructure'))->toBeFalse();
        expect((string) file_get_contents($temp . '/app/Modules/Account/Persistence/EloquentAccountRepository.php'))
            ->toContain('namespace App\Modules\Account\Persistence;')
            ->toContain('use App\Modules\Account\Domain\Contracts\AccountRepositoryInterface;');
        expect((string) file_get_contents($temp . '/app/Modules/Account/Domain/Contracts/AccountRepositoryInterface.php'))
            ->toContain('namespace App\Modules\Account\Domain\Contracts;');

        $generatedFiles = [
            // Minimal flat module (repositories sit at module root, matching User & docs)
            $temp . '/app/Modules/Order/Http/OrderController.php',
            $temp . '/app/Modules/Order/routes.php',
            $temp . '/app/Modules/Order/module.php',
            $temp . '/app/Modules/Order/OrderRepositoryInterface.php',
            $temp . '/app/Modules/Order/EloquentOrderRepository.php',
            $temp . '/app/Modules/Order/Http/InvoiceController.php',
            $temp . '/app/Modules/Order/OrderCalculatorService.php',
            $temp . '/app/Modules/Order/Http/StoreOrderRequest.php',
            // Layered module
            $temp . '/app/Modules/Catalog/Domain/Entities/CatalogEntity.php',
            $temp . '/app/Modules/Catalog/Domain/Contracts/CatalogRepositoryInterface.php',
            $temp . '/app/Modules/Catalog/Infrastructure/Persistence/Repositories/EloquentCatalogRepository.php',
            $temp . '/app/Modules/Catalog/Application/Queries/GetCatalogStatusQuery.php',
            $temp . '/app/Modules/Catalog/Presentation/Http/Controllers/CatalogController.php',
            $temp . '/app/Modules/Catalog/Providers/CatalogServiceProvider.php',
            $temp . '/app/Modules/Catalog/routes.php',
            $temp . '/app/Modules/Catalog/module.php',
            $temp . '/app/Modules/Catalog/Presentation/Http/Controllers/CategoryController.php',
            $temp . '/app/Modules/Catalog/Application/Services/CatalogPricingService.php',
            $temp . '/app/Modules/Catalog/Presentation/Http/Requests/StoreCatalogRequest.php',
            // Mixed module (Domain/Contracts + Persistence + Http)
            $temp . '/app/Modules/Account/Domain/Contracts/AccountRepositoryInterface.php',
            $temp . '/app/Modules/Account/Persistence/EloquentAccountRepository.php',
            $temp . '/app/Modules/Account/Http/AccountController.php',
            $temp . '/app/Modules/Account/Http/StoreAccountRequest.php',
            $temp . '/app/Modules/Account/AccountService.php',
        ];

        $migrations = glob($temp . '/database/migrations/*_create_orders_table.php') ?: [];
        expect($migrations)->toHaveCount(1);
        $generatedFiles[] = $migrations[0];

        $migrationCode = (string) file_get_contents($migrations[0]);
        expect($migrationCode)
            ->toContain('SchemaResolver::MASTER')
            ->toContain('$this->ensureSchema(SchemaResolver::MASTER);')
            ->toContain("\$this->table(SchemaResolver::MASTER, 'orders')");

        expect((new CommandTester($console->find('make:migration')))->execute([
            'name' => 'create_audit_logs_table',
            '--schema' => 'audit',
        ]))->toBe(Command::SUCCESS);
        $auditMigrations = glob($temp . '/database/migrations/*_create_audit_logs_table.php') ?: [];
        expect($auditMigrations)->toHaveCount(1)
            ->and((string) file_get_contents($auditMigrations[0]))
            ->toContain("\$this->table('audit', 'audit_logs')");
        $generatedFiles[] = $auditMigrations[0];

        foreach ($generatedFiles as $file) {
            expect(is_file($file))->toBeTrue('Expected generated file: ' . $file);
            $exit = 0;
            $lines = [];
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $lines, $exit);
            expect($exit)->toBe(0, 'PHP syntax check failed for ' . $file . ': ' . implode("\n", $lines));
        }

        // Minimal manifest has no providers key and boots cleanly through HTTP kernel
        $minimalManifest = require $temp . '/app/Modules/Order/module.php';
        expect($minimalManifest)->toHaveKeys(['name', 'routes'])
            ->and(array_key_exists('providers', $minimalManifest))->toBeFalse();

        require_once $temp . '/app/Modules/Order/Http/OrderController.php';
        /** @var list<string> $registeredModules */
        $registeredModules = require $temp . '/bootstrap/modules.php';
        $httpApp = (new Application($temp))
            ->withoutEnvLoading()
            ->withModules($registeredModules);
        $httpApp->boot(RuntimeMode::Http);
        $response = $httpApp->container()->make(\Larapix\Core\Http\HttpKernel::class)->handle(
            \Larapix\Core\Http\Request::create('/api/v1/order', 'GET'),
        );
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        expect($response->getStatusCode())->toBe(200)
            ->and($payload['success'])->toBeTrue()
            ->and($payload['data'])->toBe(['module' => 'order', 'status' => 'ready']);

        // P0 Route cache round-trip: optimize -> boot fresh HTTP app -> dispatch from compiled routes.php
        $optApp = (new Application($temp))
            ->withoutEnvLoading()
            ->withModules($registeredModules);
        $optApp->boot(RuntimeMode::Console);
        $optTester = new CommandTester(createConsoleKernel($optApp)->symfony()->find('optimize'));
        expect($optTester->execute([]))->toBe(Command::SUCCESS)
            ->and(is_file($temp . '/storage/framework/cache/routes.php'))->toBeTrue();

        $cachedHttpApp = (new Application($temp))
            ->withoutEnvLoading()
            ->withModules($registeredModules);
        $cachedHttpApp->boot(RuntimeMode::Http);
        $cachedResponse = $cachedHttpApp->container()->make(\Larapix\Core\Http\HttpKernel::class)->handle(
            \Larapix\Core\Http\Request::create('/api/v1/order', 'GET'),
        );
        expect($cachedResponse->getStatusCode())->toBe(200);

        // Closure route detection: optimize must skip route caching AND delete stale routes.php
        mkdir($temp . '/routes', 0777, true);
        file_put_contents($temp . '/routes/api.php', <<<'PHP'
<?php
declare(strict_types=1);
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\Router;
return static function (Router $router): void {
    $router->get('/api/v1/closure-ping', static fn() => ApiResponse::success(['pong' => true]));
};
PHP);

        $closureOptApp = (new Application($temp))
            ->withoutEnvLoading()
            ->withModules($registeredModules);
        $closureOptApp->boot(RuntimeMode::Console);
        $closureOptTester = new CommandTester(createConsoleKernel($closureOptApp)->symfony()->find('optimize'));
        expect($closureOptTester->execute([]))->toBe(Command::SUCCESS)
            ->and($closureOptTester->getDisplay())->toContain('Skipped route cache')
            ->and(is_file($temp . '/storage/framework/cache/routes.php'))->toBeFalse();

        // Fresh HTTP app boots cleanly without Closure::__set_state crash and serves closure route
        $closureHttpApp = (new Application($temp))
            ->withoutEnvLoading()
            ->withModules($registeredModules);
        $closureHttpApp->boot(RuntimeMode::Http);
        $closureRes = $closureHttpApp->container()->make(\Larapix\Core\Http\HttpKernel::class)->handle(
            \Larapix\Core\Http\Request::create('/api/v1/closure-ping', 'GET'),
        );
        expect($closureRes->getStatusCode())->toBe(200);
    } finally {
        removeDirRecursive($temp);
    }
});

it('generates APP_KEY and JWT_SECRET into .env safely without overwriting existing values unless --force is passed', function (): void {
    $temp = sys_get_temp_dir() . '/larapix-cli-keys-' . bin2hex(random_bytes(4));
    mkdir($temp . '/config', 0777, true);
    mkdir($temp . '/bootstrap', 0777, true);
    file_put_contents($temp . '/config/app.php', "<?php return ['name' => 'KeyTest', 'env' => 'testing', 'debug' => false, 'timezone' => 'UTC'];");
    file_put_contents($temp . '/.env.example', "APP_KEY=\nJWT_SECRET=\n");
    file_put_contents($temp . '/bootstrap/modules.php', "<?php\n\n\$basePath = dirname(__DIR__);\n\nreturn [\n];\n");

    try {
        $app = (new Application($temp))->withoutEnvLoading();
        $app->boot(RuntimeMode::Console);
        $console = createConsoleKernel($app)->symfony();

        expect((new CommandTester($console->find('key:generate')))->execute([]))->toBe(Command::SUCCESS);
        expect((new CommandTester($console->find('jwt:secret')))->execute([]))->toBe(Command::SUCCESS);

        $firstEnv = (string) file_get_contents($temp . '/.env');
        expect($firstEnv)->toMatch('/^APP_KEY=base64:[A-Za-z0-9+\/=]+$/m')
            ->and($firstEnv)->toMatch('/^JWT_SECRET=[a-f0-9]{64}$/m');

        // Re-running without --force preserves existing keys
        (new CommandTester($console->find('key:generate')))->execute([]);
        (new CommandTester($console->find('jwt:secret')))->execute([]);
        expect((string) file_get_contents($temp . '/.env'))->toBe($firstEnv);

        // --force rotates keys
        (new CommandTester($console->find('jwt:secret')))->execute(['--force' => true]);
        expect((string) file_get_contents($temp . '/.env'))->not->toBe($firstEnv);

        // make:module --register appends into bootstrap/modules.php idempotently
        (new CommandTester($console->find('make:module')))->execute(['name' => 'Billing', '--register' => true]);
        $modulesPhp = (string) file_get_contents($temp . '/bootstrap/modules.php');
        expect($modulesPhp)->toContain('/app/Modules/Billing/module.php');
    } finally {
        removeDirRecursive($temp);
    }
});

it('prunes expired and revoked refresh tokens via auth:prune-tokens without touching active sessions', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Console);

    $repo = new \Tests\Fixtures\InMemoryRefreshTokenRepository();
    $otpRepo = new \Tests\Fixtures\InMemoryOtpRepository();
    $app->container()->instance(\App\Modules\Auth\RefreshTokens\RefreshTokenRepositoryInterface::class, $repo);
    $app->container()->instance(\App\Modules\Auth\Otp\OtpRepositoryInterface::class, $otpRepo);

    // Active future session (must survive)
    $repo->create(1, '01950000-0000-7000-8000-000000000001', hash('sha256', 'active-token'), hash('sha256', 'at-1'), time() + 3600);
    // Expired session (must be pruned with --days=0)
    $repo->create(1, '01950000-0000-7000-8000-000000000002', hash('sha256', 'expired-token'), hash('sha256', 'at-2'), time() - 10);
    // Revoked session (must be pruned with --days=0)
    $revoked = $repo->create(1, '01950000-0000-7000-8000-000000000003', hash('sha256', 'revoked-token'), hash('sha256', 'at-3'), time() + 3600);
    $repo->revokeBySessionId($revoked->sessionId);

    $console = createConsoleKernel($app)->symfony();
    $tester = new CommandTester($console->find('auth:prune-tokens'));

    expect($tester->execute(['--days' => '0']))->toBe(Command::SUCCESS)
        ->and($tester->getDisplay())->toContain('Pruned')
        ->and($repo->findByTokenHash(hash('sha256', 'active-token')))->not->toBeNull()
        ->and($repo->findByTokenHash(hash('sha256', 'expired-token')))->toBeNull();
});

it('provisions an explicit admin via auth:create-admin and refuses to elevate an existing account', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Console);

    $userRepo = new \Tests\Fixtures\InMemoryUserRepository();
    $rbacRepo = new \Tests\Fixtures\InMemoryRbacRepository();
    $app->container()->instance(\App\Modules\User\UserRepositoryInterface::class, $userRepo);
    $app->container()->instance(\App\Modules\Auth\UserCredentialsProviderInterface::class, $userRepo);
    $app->container()->instance(\App\Modules\Auth\RbacRepositoryInterface::class, $rbacRepo);
    $app->container()->instance(\Larapix\Core\Contracts\TransactionManagerInterface::class, new \Tests\Fixtures\InMemoryTransactionManager());

    $console = createConsoleKernel($app)->symfony();
    $tester = new CommandTester($console->find('auth:create-admin'));

    // 1. Fresh admin succeeds
    expect($tester->execute([
        '--email' => 'ops@larapix.test',
        '--name' => 'Ops Admin',
        '--password' => 'SuperStrongPass123!',
    ]))->toBe(Command::SUCCESS);

    $admin = $userRepo->findByEmail('ops@larapix.test');
    expect($admin)->not->toBeNull()
        ->and($rbacRepo->getRolesForUser($admin->id))->toBe(['admin']);

    // 2. Existing standard user MUST NOT be elevated or overwritten on conflict
    $existing = $app->container()->make(\App\Modules\User\UserService::class)
        ->create('Regular User', 'regular@larapix.test', 'UserPass123!');
    expect($rbacRepo->getRolesForUser($existing->id))->toBe(['user']);

    $conflictTester = new CommandTester($console->find('auth:create-admin'));
    expect($conflictTester->execute([
        '--email' => 'regular@larapix.test',
        '--password' => 'AttackerPass123!',
    ]))->toBe(Command::FAILURE)
        ->and($conflictTester->getDisplay())->toContain('Refusing to modify password or elevate roles')
        ->and($rbacRepo->getRolesForUser($existing->id))->toBe(['user']);
});
