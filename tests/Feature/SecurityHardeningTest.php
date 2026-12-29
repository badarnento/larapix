<?php

declare(strict_types=1);

use Illuminate\Contracts\Encryption\DecryptException;
use Larapix\Core\Application\Application;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Contracts\CacheInterface;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\Router;
use Larapix\Core\Services\AesEncrypterAdapter;
use Larapix\Core\Services\CacheManager;

it('verifies every registered HTTP route enforces auth or explicit public allowlist + throttling', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Http);

    $router = $app->container()->make(Router::class);
    $routes = $router->listRoutes();

    expect($routes)->not->toBeEmpty();

    $publicReadRoutes = [
        'GET /',
        'GET /api/v1/health',
        'GET /api/v1/health/ready',
    ];

    $publicThrottledWriteRoutes = [
        'GET /api/v1/settings/public',
        'POST /api/v1/auth/login',
        'POST /api/v1/auth/send-otp',
        'POST /api/v1/auth/verify-otp',
        'POST /api/v1/auth/refresh',
        'POST /api/v1/auth/logout',
    ];

    foreach ($routes as $route) {
        foreach ($route['methods'] as $method) {
            $signature = $method . ' ' . $route['uri'];
            $middleware = $route['middleware'];

            if (in_array($signature, $publicReadRoutes, true)) {
                continue;
            }

            if (in_array($signature, $publicThrottledWriteRoutes, true)) {
                $hasThrottle = false;

                foreach ($middleware as $mw) {
                    if (str_starts_with($mw, 'throttle')) {
                        $hasThrottle = true;
                    }
                }

                expect($hasThrottle)->toBeTrue("Public write route {$signature} must enforce rate limiting.");

                continue;
            }

            expect(in_array('auth', $middleware, true))
                ->toBeTrue("Non-public route {$signature} must enforce 'auth' middleware.");
        }
    }
});

it('configures trusted proxies once at bootstrap and ignores X-Forwarded-For, Host, and Prefix unless explicitly trusted', function (): void {
    $makeApp = static function (string $proxies): Application {
        $previous = getenv('TRUSTED_PROXIES');
        putenv('TRUSTED_PROXIES=' . $proxies);
        $_ENV['TRUSTED_PROXIES'] = $proxies;
        $_SERVER['TRUSTED_PROXIES'] = $proxies;

        try {
            /** @var Application $app */
            $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
            $app->withoutEnvLoading()->boot(RuntimeMode::Http);

            $router = $app->container()->make(Router::class);
            $router->get('/api/v1/client-ip', static fn(Request $request) => ApiResponse::success([
                'ip' => $request->ip(),
                'host' => $request->getHost(),
                'base_url' => $request->getBaseUrl(),
            ]));

            return $app;
        } finally {
            if ($previous === false) {
                putenv('TRUSTED_PROXIES');
                unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
            } else {
                putenv('TRUSTED_PROXIES=' . $previous);
                $_ENV['TRUSTED_PROXIES'] = $previous;
                $_SERVER['TRUSTED_PROXIES'] = $previous;
            }
        }
    };

    // 1. Untrusted proxy: X-Forwarded-For MUST be ignored
    $untrustedKernel = $makeApp('')->container()->make(HttpKernel::class);
    $req1 = Request::create('/api/v1/client-ip', 'GET', [], [], [], [
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_HOST' => 'api.larapix.test',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.99',
        'HTTP_X_FORWARDED_HOST' => 'evil.example.test',
        'HTTP_X_FORWARDED_PREFIX' => '/spoofed',
    ]);
    $res1 = $untrustedKernel->handle($req1);
    $untrustedKernel->terminate($req1, $res1);
    $data1 = json_decode((string) $res1->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];

    expect($data1['ip'])->toBe('10.0.0.5')
        ->and($data1['host'])->toBe('api.larapix.test')
        ->and($data1['base_url'])->toBe('');

    // 2. Trusted proxy: X-Forwarded-For is honored, while X-Forwarded-Host and X-Forwarded-Prefix stay ignored by default
    $trustedKernel = $makeApp('10.0.0.5')->container()->make(HttpKernel::class);
    $req2 = Request::create('/api/v1/client-ip', 'GET', [], [], [], [
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_HOST' => 'api.larapix.test',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.99',
        'HTTP_X_FORWARDED_HOST' => 'evil.example.test',
        'HTTP_X_FORWARDED_PREFIX' => '/spoofed',
    ]);
    $res2 = $trustedKernel->handle($req2);
    $trustedKernel->terminate($req2, $res2);
    $data2 = json_decode((string) $res2->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];

    expect($data2['ip'])->toBe('203.0.113.99')
        ->and($data2['host'])->toBe('api.larapix.test')
        ->and($data2['base_url'])->toBe('');

    // 3. Re-booting untrusted app resets bootstrap state cleanly
    $untrustedAgainKernel = $makeApp('')->container()->make(HttpKernel::class);
    $req3 = Request::create('/api/v1/client-ip', 'GET', [], [], [], [
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.99',
    ]);
    $res3 = $untrustedAgainKernel->handle($req3);
    $untrustedAgainKernel->terminate($req3, $res3);
    $ip3 = json_decode((string) $res3->getContent(), true, 512, JSON_THROW_ON_ERROR)['data']['ip'];

    expect($ip3)->toBe('10.0.0.5');
});

it('handles CORS credentials safely and rejects disallowed origins', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Http);

    $app->config()->set('http.cors.allowed_origins', 'https://app.example.com');
    $app->config()->set('http.cors.supports_credentials', true);

    $kernel = $app->container()->make(HttpKernel::class);

    $allowedReq = Request::create('/api/v1/health', 'GET', [], [], [], ['HTTP_ORIGIN' => 'https://app.example.com']);
    $allowedRes = $kernel->handle($allowedReq);
    $kernel->terminate($allowedReq, $allowedRes);

    expect($allowedRes->headers->get('Access-Control-Allow-Origin'))->toBe('https://app.example.com')
        ->and($allowedRes->headers->get('Access-Control-Allow-Credentials'))->toBe('true')
        ->and($allowedRes->headers->get('Vary'))->toContain('Origin');

    $evilReq = Request::create('/api/v1/health', 'GET', [], [], [], ['HTTP_ORIGIN' => 'https://evil.example.com']);
    $evilRes = $kernel->handle($evilReq);
    $kernel->terminate($evilReq, $evilRes);

    expect($evilRes->headers->has('Access-Control-Allow-Origin'))->toBeFalse();

    // Wildcard '*' + supports_credentials=true MUST fail closed (never reflect arbitrary origins)
    $app->config()->set('http.cors.allowed_origins', '*');
    $app->config()->set('http.cors.supports_credentials', true);
    $wildcardCredReq = Request::create('/api/v1/health', 'GET', [], [], [], ['HTTP_ORIGIN' => 'https://attacker.example.com']);
    $wildcardCredRes = $kernel->handle($wildcardCredReq);
    $kernel->terminate($wildcardCredReq, $wildcardCredRes);

    expect($wildcardCredRes->headers->has('Access-Control-Allow-Origin'))->toBeFalse()
        ->and($wildcardCredRes->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();
});

it('encrypts and decrypts payloads with AES-256-CBC, rejects tampering, and fails closed on weak keys', function (): void {
    $validKey = 'base64:' . base64_encode(random_bytes(32));
    $encrypter = new AesEncrypterAdapter($validKey);

    $cipher = $encrypter->encrypt('sensitive-api-secret');

    expect($cipher)->not->toBe('sensitive-api-secret')
        ->and($encrypter->decrypt($cipher))->toBe('sensitive-api-secret');

    expect(static fn() => $encrypter->decrypt($cipher . 'tampered'))
        ->toThrow(DecryptException::class);

    $weak = new AesEncrypterAdapter('short-key');
    expect(static fn() => $weak->encrypt('data'))
        ->toThrow(ConfigurationException::class, 'exactly 32 bytes');
});

it('caches values cleanly via CacheManager across array and file stores', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Console);

    $cache = $app->container()->make(CacheInterface::class);
    $calls = 0;

    $first = $cache->remember('bench.key', 60, static function () use (&$calls): string {
        $calls++;

        return 'computed-value';
    });

    $second = $cache->remember('bench.key', 60, static function () use (&$calls): string {
        $calls++;

        return 'should-not-run';
    });

    expect($first)->toBe('computed-value')
        ->and($second)->toBe('computed-value')
        ->and($calls)->toBe(1)
        ->and($cache->has('bench.key'))->toBeTrue()
        ->and($cache->forget('bench.key'))->toBeTrue()
        ->and($cache->has('bench.key'))->toBeFalse();

    // File store in isolated temp directory
    $tempCache = sys_get_temp_dir() . '/larapix-cache-test-' . bin2hex(random_bytes(4));
    $app->config()->set('cache.stores.temp_file', ['driver' => 'file', 'path' => $tempCache]);

    try {
        $manager = $app->container()->make(CacheManager::class);
        $fileStore = $manager->store('temp_file');
        $fileStore->put('k1', 'v1', 60);

        expect($fileStore->get('k1'))->toBe('v1');

        // Multi-worker rate limiter: two independent CacheManagers sharing the same file store
        $sharedConfig = new \Larapix\Core\Application\ConfigRepository([
            'cache' => [
                'default' => 'temp_file',
                'prefix' => 'larapix_test',
                'stores' => [
                    'temp_file' => ['driver' => 'file', 'path' => $tempCache],
                ],
            ],
        ]);
        $workerA = new \Larapix\Core\Services\CacheRateLimiterStore(new CacheManager($sharedConfig, $app->basePath()));
        $workerB = new \Larapix\Core\Services\CacheRateLimiterStore(new CacheManager($sharedConfig, $app->basePath()));

        expect($workerA->hit('shared-client', 60)['attempts'])->toBe(1)
            ->and($workerB->hit('shared-client', 60)['attempts'])->toBe(2)
            ->and($workerA->hit('shared-client', 60)['attempts'])->toBe(3);

        $workerB->clear('shared-client');
        expect($workerA->hit('shared-client', 60)['attempts'])->toBe(1);

        $fileStore->clear();
        expect($fileStore->get('k1'))->toBeNull();
    } finally {
        if (is_dir($tempCache)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tempCache, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iterator as $item) {
                /** @var SplFileInfo $item */
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }

            rmdir($tempCache);
        }
    }
});
