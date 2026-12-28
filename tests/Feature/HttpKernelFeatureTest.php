<?php

declare(strict_types=1);

use Larapix\Core\Application\Application;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Application\Uuid;
use Larapix\Core\Contracts\AuthenticatableInterface;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Larapix\Core\Http\Router;

function createHttpApp(): Application
{
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Http);

    return $app;
}

it('serves minimal safe service metadata on GET / without leaking environment or runtime internals', function (): void {
    $app = createHttpApp();
    $kernel = $app->container()->make(HttpKernel::class);

    $req = Request::create('/', 'GET');
    $res = $kernel->handle($req);
    $kernel->terminate($req, $res);

    $body = json_decode((string) $res->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($res->getStatusCode())->toBe(200)
        ->and($body['success'])->toBeTrue()
        ->and($body['data'])->toBe([
            'service' => 'Larapix',
            'status' => 'ok',
        ])
        ->and(array_key_exists('environment', $body['data']))->toBeFalse()
        ->and(array_key_exists('debug', $body['data']))->toBeFalse()
        ->and(array_key_exists('php_version', $body['data']))->toBeFalse();
});

it('serves GET /api/v1/health and /api/v1/health/ready with security headers and request correlation', function (): void {
    $app = createHttpApp();
    $kernel = $app->container()->make(HttpKernel::class);

    $req = Request::create('/api/v1/health', 'GET');
    $res = $kernel->handle($req);
    $kernel->terminate($req, $res);

    $body = json_decode((string) $res->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $requestId = $res->headers->get('X-Request-Id');

    expect($res->getStatusCode())->toBe(200)
        ->and(is_string($requestId) && Uuid::isValid($requestId))->toBeTrue()
        ->and($body['success'])->toBeTrue()
        ->and($body['data']['status'])->toBe('ok')
        ->and(array_key_exists('environment', $body['data']))->toBeFalse()
        ->and(array_key_exists('runtime', $body['data']))->toBeFalse()
        ->and(array_key_exists('meta', $body))->toBeFalse()
        ->and($res->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($res->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($res->headers->has('X-Powered-By'))->toBeFalse();

    $readyReq = Request::create('/api/v1/health/ready', 'GET');
    $readyRes = $kernel->handle($readyReq);
    $kernel->terminate($readyReq, $readyRes);
    $readyBody = json_decode((string) $readyRes->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($readyRes->getStatusCode())->toBe(200)
        ->and($readyBody['data']['ready'])->toBeTrue()
        ->and($readyBody['data']['checks']['database'])->toBe('skipped');

    // Enabling DB readiness check returns 503 when DB is unreachable while liveness stays 200
    $app->config()->set('http.health.check_database', true);
    $app->config()->set('database.default', 'nonexistent_conn');

    $failedReadyReq = Request::create('/api/v1/health/ready', 'GET');
    $failedReadyRes = $kernel->handle($failedReadyReq);
    $kernel->terminate($failedReadyReq, $failedReadyRes);
    $failedReadyBody = json_decode((string) $failedReadyRes->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($failedReadyRes->getStatusCode())->toBe(503)
        ->and($failedReadyBody['success'])->toBeFalse()
        ->and($failedReadyBody['errors']['database'])->toBe('Database connectivity check failed.');

    $liveAfterFail = $kernel->handle(Request::create('/api/v1/health', 'GET'));
    expect($liveAfterFail->getStatusCode())->toBe(200);
});

it('preserves valid UUID X-Request-Id headers and rejects forged non-UUID values', function (): void {
    $app = createHttpApp();
    $kernel = $app->container()->make(HttpKernel::class);

    $validId = Uuid::generate();
    $req1 = Request::create('/api/v1/health', 'GET', [], [], [], ['HTTP_X_REQUEST_ID' => $validId]);
    $res1 = $kernel->handle($req1);
    $kernel->terminate($req1, $res1);

    expect($res1->headers->get('X-Request-Id'))->toBe($validId);

    $req2 = Request::create('/api/v1/health', 'GET', [], [], [], ['HTTP_X_REQUEST_ID' => "forged\ninjection"]);
    $res2 = $kernel->handle($req2);
    $kernel->terminate($req2, $res2);

    $returnedId = $res2->headers->get('X-Request-Id');
    expect($returnedId)->not->toBe("forged\ninjection")
        ->and(is_string($returnedId) && Uuid::isValid($returnedId))->toBeTrue()
        ->and($req2->headers->get('X-Request-Id'))->toBe($returnedId);
});

it('keeps all compiled global middleware stateless or resettable for worker safety', function (): void {
    $app = createHttpApp();
    $kernel = $app->container()->make(HttpKernel::class);

    expect($kernel->globalMiddleware())->not->toBeEmpty();

    foreach ($kernel->globalMiddleware() as $middlewareClass) {
        $reflection = new ReflectionClass($middlewareClass);

        if ($reflection->implementsInterface(\Larapix\Core\Contracts\ResettableInterface::class)) {
            continue;
        }

        foreach ($reflection->getProperties() as $property) {
            expect($property->isReadOnly())
                ->toBeTrue(sprintf(
                    'Global middleware %s::$%s must be readonly (stateless) or implement ResettableInterface because HttpKernel compiles global middleware once per worker.',
                    $middlewareClass,
                    $property->getName(),
                ));
        }
    }
});

it('handles CORS preflight with empty 204 and attaches CORS + security headers on error responses', function (): void {
    $app = createHttpApp();
    $kernel = $app->container()->make(HttpKernel::class);

    $preflight = Request::create('/api/v1/health', 'OPTIONS', [], [], [], [
        'HTTP_ORIGIN' => 'https://client.example.com',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
    ]);
    $preRes = $kernel->handle($preflight);
    $kernel->terminate($preflight, $preRes);

    expect($preRes->getStatusCode())->toBe(204)
        ->and($preRes->getContent())->toBe('')
        ->and($preRes->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($preRes->headers->get('Access-Control-Expose-Headers'))->toContain('X-Request-Id');

    // 404 route error must still receive CORS & security headers
    $notFound = Request::create('/api/v1/does-not-exist', 'GET', [], [], [], [
        'HTTP_ORIGIN' => 'https://client.example.com',
    ]);
    $notFoundRes = $kernel->handle($notFound);
    $kernel->terminate($notFound, $notFoundRes);
    $body = json_decode((string) $notFoundRes->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($notFoundRes->getStatusCode())->toBe(404)
        ->and($body['success'])->toBeFalse()
        ->and($notFoundRes->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($notFoundRes->headers->get('X-Content-Type-Options'))->toBe('nosniff');

    // 405 Method Not Allowed
    $wrongMethod = Request::create('/api/v1/health', 'POST');
    $wrongMethodRes = $kernel->handle($wrongMethod);
    $kernel->terminate($wrongMethod, $wrongMethodRes);

    expect($wrongMethodRes->getStatusCode())->toBe(405);
});

it('enforces header-only constant-time API key auth and rejects query-string keys', function (): void {
    $app = createHttpApp();
    $app->config()->set('http.api_key.keys', 'alpha-secret, beta-secret');

    $router = $app->container()->make(Router::class);
    $router->get('/api/v1/protected', static fn() => ApiResponse::success(['ok' => true]))
        ->middleware(['api.key']);

    $kernel = $app->container()->make(HttpKernel::class);

    // Query string bypass attempt MUST fail
    $queryAttempt = Request::create('/api/v1/protected?api_key=alpha-secret', 'GET');
    $queryRes = $kernel->handle($queryAttempt);
    $kernel->terminate($queryAttempt, $queryRes);
    expect($queryRes->getStatusCode())->toBe(401);

    // Wrong header key MUST fail
    $wrongKey = Request::create('/api/v1/protected', 'GET', [], [], [], ['HTTP_X_API_KEY' => 'wrong']);
    $wrongRes = $kernel->handle($wrongKey);
    $kernel->terminate($wrongKey, $wrongRes);
    expect($wrongRes->getStatusCode())->toBe(401);

    // Valid trimmed header key succeeds
    $validKey = Request::create('/api/v1/protected', 'GET', [], [], [], ['HTTP_X_API_KEY' => 'beta-secret']);
    $validRes = $kernel->handle($validKey);
    $kernel->terminate($validKey, $validRes);
    expect($validRes->getStatusCode())->toBe(200);
});

it('enforces rate limiting and returns 429 with Retry-After and rate limit headers', function (): void {
    $app = createHttpApp();
    $router = $app->container()->make(Router::class);
    $router->get('/api/v1/limited', static fn() => ApiResponse::success(['ok' => true]))
        ->middleware(['throttle:2,60']);

    $kernel = $app->container()->make(HttpKernel::class);

    $r1 = $kernel->handle($req1 = Request::create('/api/v1/limited', 'GET'));
    $kernel->terminate($req1, $r1);

    $r2 = $kernel->handle($req2 = Request::create('/api/v1/limited', 'GET'));
    $kernel->terminate($req2, $r2);

    $r3 = $kernel->handle($req3 = Request::create('/api/v1/limited', 'GET'));
    $kernel->terminate($req3, $r3);

    expect($r1->getStatusCode())->toBe(200)
        ->and($r1->headers->get('X-RateLimit-Limit'))->toBe('2')
        ->and($r1->headers->get('X-RateLimit-Remaining'))->toBe('1')
        ->and($r2->getStatusCode())->toBe(200)
        ->and($r2->headers->get('X-RateLimit-Remaining'))->toBe('0')
        ->and($r3->getStatusCode())->toBe(429)
        ->and($r3->headers->has('Retry-After'))->toBeTrue();
});

it('isolates scoped bindings, Request, and RequestContext across sequential worker requests even after exceptions', function (): void {
    $app = createHttpApp();
    $app->container()->scoped('request.marker', static fn(): stdClass => new stdClass());

    $seenMarkers = [];
    $router = $app->container()->make(Router::class);

    $router->get('/api/v1/worker-req-1', static function (RequestContext $context) use ($app, &$seenMarkers): never {
        $seenMarkers[] = spl_object_id($app->container()->make('request.marker'));
        $context->setUser(new class implements AuthenticatableInterface {
            public function getAuthIdentifier(): int|string
            {
                return 999;
            }

            public function getAuthClaims(): array
            {
                return [];
            }
        });
        $context->setAttribute('secret', 'user-999-data');

        throw new RuntimeException('Simulated unhandled failure in request 1');
    });

    $router->get('/api/v1/worker-req-2', static function (RequestContext $context) use ($app, &$seenMarkers) {
        $seenMarkers[] = spl_object_id($app->container()->make('request.marker'));

        return ApiResponse::success([
            'user' => $context->user()?->getAuthIdentifier(),
            'secret' => $context->attribute('secret'),
        ], 'OK', 200, $context->requestId());
    });

    $kernel = $app->container()->make(HttpKernel::class);

    $req1 = Request::create('/api/v1/worker-req-1', 'GET');
    $res1 = $kernel->handle($req1);
    $kernel->terminate($req1, $res1);

    $req2 = Request::create('/api/v1/worker-req-2', 'GET');
    $res2 = $kernel->handle($req2);
    $kernel->terminate($req2, $res2);

    $body2 = json_decode((string) $res2->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($res1->getStatusCode())->toBe(500)
        ->and($res2->getStatusCode())->toBe(200)
        ->and($body2['data']['user'])->toBeNull()
        ->and($body2['data']['secret'])->toBeNull()
        ->and($res1->headers->get('X-Request-Id'))->not->toBe($res2->headers->get('X-Request-Id'))
        ->and($seenMarkers)->toHaveCount(2)
        ->and($seenMarkers[0])->not->toBe($seenMarkers[1]);
});
