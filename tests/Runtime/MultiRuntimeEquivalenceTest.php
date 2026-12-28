<?php

declare(strict_types=1);

use Larapix\Core\Application\Application;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Contracts\AuthenticatableInterface;
use Larapix\Core\Contracts\ResettableInterface;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Larapix\Core\Http\ResetFailureException;
use Larapix\Core\Http\ResponseEmitter;
use Larapix\Core\Http\Router;
use Larapix\Core\Runtime\FrankenPhpWorkerRuntime;
use Larapix\Core\Runtime\RuntimeManager;
use Larapix\Core\Runtime\SingleRequestRuntime;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Tests\Fixtures\ScopedDependencyController;
use Tests\Fixtures\ScopedMarker;

function bootRuntimeApp(): Application
{
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Http);

    return $app;
}

it('resolves all 3 supported HTTP runtimes via RuntimeManager and rejects invalid drivers', function (): void {
    $app = bootRuntimeApp();
    $manager = new RuntimeManager();

    $builtin = $manager->createHttpRuntime($app, 'builtin');
    $fpm = $manager->createHttpRuntime($app, 'fpm');
    $worker = $manager->createHttpRuntime($app, 'frankenphp');

    expect($builtin)->toBeInstanceOf(SingleRequestRuntime::class)
        ->and($builtin->name())->toBe('builtin')
        ->and($builtin->isPersistent())->toBeFalse()
        ->and($fpm)->toBeInstanceOf(SingleRequestRuntime::class)
        ->and($fpm->name())->toBe('fpm')
        ->and($worker)->toBeInstanceOf(FrankenPhpWorkerRuntime::class)
        ->and($worker->name())->toBe('frankenphp:worker')
        ->and($worker->isPersistent())->toBeTrue();

    expect(static fn() => $manager->createHttpRuntime($app, 'swoole'))
        ->toThrow(ConfigurationException::class, 'Unsupported HTTP runtime driver');
});

it('produces identical HTTP behavior across Built-in, FrankenPHP Worker, and PHP-FPM adapters', function (): void {
    $app = bootRuntimeApp();
    $router = $app->container()->make(Router::class);

    $router->post('/api/v1/runtime-upload', static function (Request $request, RequestContext $context) {
        $file = $request->file('document');
        $name = $file instanceof UploadedFile ? $file->getClientOriginalName() : null;

        return ApiResponse::success(['filename' => $name], 'Uploaded', 200, $context->requestId());
    });

    $manager = new RuntimeManager();
    $runtimes = [
        $manager->createHttpRuntime($app, 'builtin'),
        $manager->createHttpRuntime($app, 'frankenphp'),
        $manager->createHttpRuntime($app, 'fpm'),
    ];

    $tmpFile = tempnam(sys_get_temp_dir(), 'larapix_upload_');
    file_put_contents((string) $tmpFile, 'sample-upload-bytes');

    try {
        foreach ($runtimes as $runtime) {
            // 1. Health endpoint
            $healthRes = $runtime->handleOnce(Request::create('/api/v1/health', 'GET'));
            $healthBody = json_decode((string) $healthRes->getContent(), true, 512, JSON_THROW_ON_ERROR);

            expect($healthRes->getStatusCode())->toBe(200)
                ->and($healthBody['data']['status'])->toBe('ok')
                ->and($healthRes->headers->get('X-Content-Type-Options'))->toBe('nosniff')
                ->and($healthRes->headers->has('X-Request-Id'))->toBeTrue();

            // 2. JSON validation error (422)
            $loginReq = Request::create(
                '/api/v1/auth/login',
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://127.0.0.1:8400'],
                json_encode(['email' => 'bad'], JSON_THROW_ON_ERROR),
            );
            $loginRes = $runtime->handleOnce($loginReq);
            $loginBody = json_decode((string) $loginRes->getContent(), true, 512, JSON_THROW_ON_ERROR);

            expect($loginRes->getStatusCode())->toBe(422)
                ->and($loginBody['errors'])->toHaveKeys(['email', 'password']);

            // 3. File upload handling
            $upload = new UploadedFile((string) $tmpFile, 'report.txt', 'text/plain', null, true);
            $uploadReq = Request::create('/api/v1/runtime-upload', 'POST', [], [], ['document' => $upload]);
            $uploadRes = $runtime->handleOnce($uploadReq);
            $uploadBody = json_decode((string) $uploadRes->getContent(), true, 512, JSON_THROW_ON_ERROR);

            expect($uploadRes->getStatusCode())->toBe(200)
                ->and($uploadBody['data']['filename'])->toBe('report.txt');
        }
    } finally {
        if (is_string($tmpFile) && is_file($tmpFile)) {
            unlink($tmpFile);
        }
    }
});

it('executes FrankenPhpWorkerRuntime loop with max_requests recycling and per-request state isolation', function (): void {
    $app = bootRuntimeApp();
    $app->container()->scoped('worker.scoped', static fn(): stdClass => new stdClass());

    $router = $app->container()->make(Router::class);
    $observedScopedIds = [];
    $observedUsers = [];

    $router->get('/api/v1/worker-step-1', static function (RequestContext $context) use ($app, &$observedScopedIds): never {
        $observedScopedIds[] = spl_object_id($app->container()->make('worker.scoped'));
        $context->setUser(new class implements AuthenticatableInterface {
            public function getAuthIdentifier(): int|string
            {
                return 'leaked-if-broken';
            }

            public function getAuthClaims(): array
            {
                return [];
            }
        });

        throw new RuntimeException('Crash in worker request 1');
    });

    $router->get('/api/v1/worker-step-2', static function (RequestContext $context) use ($app, &$observedScopedIds, &$observedUsers) {
        $observedScopedIds[] = spl_object_id($app->container()->make('worker.scoped'));
        $observedUsers[] = $context->user()?->getAuthIdentifier();

        return ApiResponse::success(['ok' => true], 'OK', 200, $context->requestId());
    });

    $queue = [
        Request::create('/api/v1/worker-step-1', 'GET'),
        Request::create('/api/v1/worker-step-2', 'GET'),
        Request::create('/api/v1/worker-step-2', 'GET'),
        Request::create('/api/v1/worker-step-2', 'GET'), // Must not execute due to maxRequests=3
    ];

    $index = 0;

    $worker = new FrankenPhpWorkerRuntime(
        kernel: $app->container()->make(HttpKernel::class),
        emitter: new ResponseEmitter(),
        maxRequests: 3,
        loopRunner: static function (Closure $handler) use (&$index, $queue): bool {
            ob_start();
            try {
                $handler();
            } finally {
                ob_end_clean();
            }

            return $index < count($queue);
        },
        requestFactory: static function () use (&$index, $queue): Request {
            return $queue[$index++];
        },
    );

    $exitCode = $worker->run();

    expect($exitCode)->toBe(0)
        ->and($worker->handledRequests())->toBe(3)
        ->and($observedUsers)->toBe([null, null])
        ->and($observedScopedIds)->toHaveCount(3)
        ->and(count(array_unique($observedScopedIds)))->toBe(3);
});

it('builds a valid PHP built-in server command referencing router.php', function (): void {
    $cmd = RuntimeManager::builtInServerCommand(dirname(__DIR__, 2), '127.0.0.1', 8099, '/usr/bin/php');

    expect($cmd[0])->toBe('/usr/bin/php')
        ->and($cmd[1])->toBe('-S')
        ->and($cmd[2])->toBe('127.0.0.1:8099')
        ->and($cmd[3])->toBe('-t')
        ->and($cmd[4])->toEndWith('/public')
        ->and(is_file($cmd[5]))->toBeTrue();
});

it('flushes router cached controllers so successive worker requests get fresh scoped dependencies', function (): void {
    $app = bootRuntimeApp();
    $app->container()->scoped(ScopedMarker::class, static fn(): ScopedMarker => new ScopedMarker());

    $router = $app->container()->make(Router::class);
    $router->get('/api/v1/scoped-controller', ScopedDependencyController::class);

    $kernel = $app->container()->make(HttpKernel::class);

    $req1 = Request::create('/api/v1/scoped-controller', 'GET');
    $res1 = $kernel->handle($req1);
    $kernel->terminate($req1, $res1);
    $body1 = json_decode((string) $res1->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($router->underlying()->current())->toBeNull()
        ->and($router->underlying()->getCurrentRequest())->toBeNull();

    $req2 = Request::create('/api/v1/scoped-controller', 'GET');
    $res2 = $kernel->handle($req2);
    $kernel->terminate($req2, $res2);
    $body2 = json_decode((string) $res2->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($res1->getStatusCode())->toBe(200)
        ->and($res2->getStatusCode())->toBe(200)
        ->and($body1['data']['controller_id'])->not->toBe($body2['data']['controller_id'])
        ->and($body1['data']['marker_id'])->not->toBe($body2['data']['marker_id']);
});

it('attempts remaining resets, flushes container bindings, and retires the worker when cleanup throws', function (): void {
    $app = bootRuntimeApp();
    $app->container()->scoped('cleanup.scoped', static fn(): stdClass => new stdClass());

    $secondResetRan = false;

    $app->resettables()->register(new class implements ResettableInterface {
        public function reset(): void
        {
            throw new RuntimeException('Simulated DB rollback failure');
        }
    });

    $app->resettables()->register(new class ($secondResetRan) implements ResettableInterface {
        public function __construct(private bool &$flag) {}

        public function reset(): void
        {
            $this->flag = true;
        }
    });

    $scopedBefore = $app->container()->make('cleanup.scoped');

    $worker = new FrankenPhpWorkerRuntime(
        kernel: $app->container()->make(HttpKernel::class),
        emitter: new ResponseEmitter(),
        maxRequests: 5,
        loopRunner: static function (Closure $handler): bool {
            ob_start();
            try {
                $handler();
            } finally {
                ob_end_clean();
            }

            return true;
        },
        requestFactory: static fn(): Request => Request::create('/api/v1/health', 'GET'),
    );

    $exitCode = $worker->run();

    expect($exitCode)->toBe(1)
        ->and($worker->handledRequests())->toBe(1)
        ->and($worker->wasRetiredDueToCleanupFailure())->toBeTrue()
        ->and($worker->lastCleanupError())->toBeInstanceOf(ResetFailureException::class)
        ->and($secondResetRan)->toBeTrue()
        ->and($app->container()->make('cleanup.scoped'))->not->toBe($scopedBefore);
});

it('propagates non-zero worker runtime exit codes through public/worker.php', function (): void {
    $root = dirname(__DIR__, 2);
    $temp = sys_get_temp_dir() . '/larapix-worker-entry-' . bin2hex(random_bytes(4));
    mkdir($temp . '/public', 0777, true);
    mkdir($temp . '/bootstrap', 0777, true);
    symlink($root . '/vendor', $temp . '/vendor');
    copy($root . '/public/worker.php', $temp . '/public/worker.php');

    try {
        $stubTemplate = <<<'PHP'
<?php
declare(strict_types=1);
use Larapix\Core\Http\Request;
use Larapix\Core\Runtime\HttpRuntimeInterface;
use Symfony\Component\HttpFoundation\Response;

return static function (?string $driver = null): HttpRuntimeInterface {
    return new class implements HttpRuntimeInterface {
        public function name(): string { return 'frankenphp:worker'; }
        public function isPersistent(): bool { return true; }
        public function handleOnce(Request $request): Response { return new Response('', 200); }
        public function run(): int { return %d; }
    };
};
PHP;

        // Normal recycle -> exit 0
        file_put_contents($temp . '/bootstrap/runtime.php', sprintf($stubTemplate, 0));
        $out0 = [];
        $code0 = -1;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($temp . '/public/worker.php') . ' 2>&1', $out0, $code0);
        expect($code0)->toBe(0);

        // Cleanup failure -> exit 1
        file_put_contents($temp . '/bootstrap/runtime.php', sprintf($stubTemplate, 1));
        $out1 = [];
        $code1 = -1;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($temp . '/public/worker.php') . ' 2>&1', $out1, $code1);
        expect($code1)->toBe(1)
            ->and(implode("\n", $out1))->toContain('failed request cleanup');
    } finally {
        @unlink($temp . '/public/worker.php');
        @unlink($temp . '/bootstrap/runtime.php');
        @unlink($temp . '/vendor');
        @rmdir($temp . '/public');
        @rmdir($temp . '/bootstrap');
        @rmdir($temp);
    }
});

it('resolves global middleware against each request and releases matched route parameters', function (bool $scoped): void {
    $app = bootRuntimeApp();
    $kernel = $app->container()->make(HttpKernel::class);
    $route = $app->container()->make(Router::class)->get('/probe/{id}', static fn(string $id) => ApiResponse::success(['id' => $id]));
    if ($scoped) {
        $app->container()->scoped(Tests\Fixtures\RequestProbeMiddleware::class);
    }
    $kernel->pushMiddleware(Tests\Fixtures\RequestProbeMiddleware::class);
    $worker = new FrankenPhpWorkerRuntime($kernel, new ResponseEmitter());
    foreach (['first', 'second'] as $id) {
        $request = Request::create('/probe/' . $id, 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $id]);
        $response = $worker->handleOnce($request);
        expect($response->headers->get('X-Probe'))->toBe($id . '/1')
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and(json_decode((string) $response->getContent(), true)['data']['id'])->toBe($id)
            ->and($app->container()->bound(Illuminate\Routing\Route::class))->toBeFalse()
            ->and($route->hasParameters())->toBeFalse();
    }
})->with([false, true]);

it('terminates request bindings after a streamed response fails during emission', function (): void {
    $app = bootRuntimeApp();
    $app->container()->make(Router::class)->get('/stream', static fn() => new Symfony\Component\HttpFoundation\StreamedResponse(
        static fn() => throw new RuntimeException('stream failed'),
    ));
    $worker = new FrankenPhpWorkerRuntime(
        $app->container()->make(HttpKernel::class),
        new ResponseEmitter(),
        loopRunner: static function (Closure $handle): bool {
            $handle();

            return false;
        },
        requestFactory: static fn() => Request::create('/stream'),
    );
    expect(fn() => $worker->run())->toThrow(RuntimeException::class, 'stream failed')
        ->and($app->container()->bound(Request::class))->toBeFalse()
        ->and($app->container()->make(Router::class)->underlying()->current())->toBeNull();
});
