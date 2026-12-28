<?php

declare(strict_types=1);

use App\Modules\Auth\FirebaseJwtTokenService;
use App\Modules\Auth\Otp\OtpRepositoryInterface;
use App\Modules\Auth\Rbac\RbacService;
use App\Modules\Auth\RbacRepositoryInterface;
use App\Modules\Auth\RefreshTokens\RefreshTokenRepositoryInterface;
use App\Modules\Auth\UserCredentialsProviderInterface;
use App\Modules\User\UserRepositoryInterface;
use App\Modules\User\UserService;
use Database\Seeders\DatabaseSeeder;
use Larapix\Core\Application\Application;
use Larapix\Core\Application\ConfigRepository;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\Env;
use Larapix\Core\Application\LifecycleException;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Console\Commands\CacheClearCommand;
use Larapix\Core\Console\Commands\EnvFileWriter;
use Larapix\Core\Contracts\RateLimiterStoreInterface;
use Larapix\Core\Contracts\TransactionManagerInterface;
use Larapix\Core\Database\MigrationRunner;
use Larapix\Core\Database\SeederRunner;
use Larapix\Core\Http\ExceptionRenderer;
use Larapix\Core\Http\HttpException;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Middleware\InMemoryRateLimiterStore;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Larapix\Core\Http\ResettableRegistry;
use Larapix\Core\Services\CacheManager;
use Larapix\Core\Services\CacheRateLimiterStore;
use Larapix\Core\Services\SensitiveDataRedactor;
use Larapix\Extensions\Filesystem\LocalStorageDriver;
use Larapix\Extensions\Queue\InMemoryQueueDriver;
use Larapix\Extensions\Queue\JobInterface;
use Larapix\Extensions\Queue\QueueWorker;
use Larapix\Extensions\Redis\RedisClientInterface;
use Larapix\Extensions\Redis\RedisRateLimiterStore;
use Larapix\Extensions\Scheduler\ScheduleRegistry;
use Monolog\Level;
use Monolog\LogRecord;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\InMemoryOtpRepository;
use Tests\Fixtures\InMemoryRbacRepository;
use Tests\Fixtures\InMemoryRefreshTokenRepository;
use Tests\Fixtures\InMemoryTransactionManager;
use Tests\Fixtures\InMemoryUserRepository;
use Tests\Fixtures\ScopedMarker;

/**
 * @param  array<string, mixed>  $authOverrides
 */
function hardeningBootApp(array $authOverrides = []): Application
{
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Http);

    foreach ($authOverrides as $key => $value) {
        $app->config()->set('auth.' . $key, $value);
    }

    if (extension_loaded('pdo_sqlite')) {
        $app->container()->make(MigrationRunner::class)->migrate();
        $app->container()->make(RbacRepositoryInterface::class)->seedDefaults();
    } else {
        $users = new InMemoryUserRepository();
        $rbac = new InMemoryRbacRepository();
        $refresh = new InMemoryRefreshTokenRepository($users);
        $otps = new InMemoryOtpRepository();

        $app->container()->instance(UserRepositoryInterface::class, $users);
        $app->container()->instance(UserCredentialsProviderInterface::class, $users);
        $app->container()->instance(RbacRepositoryInterface::class, $rbac);
        $app->container()->instance(RefreshTokenRepositoryInterface::class, $refresh);
        $app->container()->instance(OtpRepositoryInterface::class, $otps);
        $app->container()->instance(TransactionManagerInterface::class, new InMemoryTransactionManager());
    }

    return $app;
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $cookies
 * @param  array<string, string>  $originHeaders
 * @return array{status: int, body: mixed, raw: string, response: Response, cookies: array<string, Cookie>}
 */
function hardeningSendJson(
    HttpKernel $kernel,
    string $method,
    string $uri,
    array $payload = [],
    ?string $bearer = null,
    array $cookies = [],
    array $originHeaders = ['HTTP_ORIGIN' => 'http://127.0.0.1:8400'],
): array {
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', ...$originHeaders];

    if ($bearer !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearer;
    }

    $content = $payload !== [] ? json_encode($payload, JSON_THROW_ON_ERROR) : null;
    $request = Request::create($uri, $method, [], $cookies, [], $server, $content);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    $raw = (string) $response->getContent();
    $decoded = $raw !== '' ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : null;
    $responseCookies = [];

    foreach ($response->headers->getCookies() as $cookie) {
        $responseCookies[$cookie->getName()] = $cookie;
    }

    return [
        'status' => $response->getStatusCode(),
        'body' => $decoded,
        'raw' => $raw,
        'response' => $response,
        'cookies' => $responseCookies,
    ];
}

function hardeningSeedAdmin(Application $app, string $email = 'admin@larapix.test', string $password = 'AdminSecret123!'): void
{
    $rbac = $app->container()->make(RbacRepositoryInterface::class);
    $rbac->seedDefaults();
    $admin = $app->container()->make(UserService::class)->create('Test Admin', $email, $password);
    $rbac->syncUserRoles($admin->id, ['admin']);
}

function hardeningRemoveDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $items = scandir($dir) ?: [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path) && ! is_link($path)) {
            hardeningRemoveDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

it('blocks demoted admin self-re-escalation, invalidates sessions on role-permission changes, and prevents admin lockout', function (): void {
    $app = hardeningBootApp();
    $app->container()->make(SeederRunner::class)->run(DatabaseSeeder::class);
    hardeningSeedAdmin($app, 'admin1@larapix.test', 'AdminSecret123!');
    $kernel = $app->container()->make(HttpKernel::class);

    $admin1Login = hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'admin1@larapix.test',
        'password' => 'AdminSecret123!',
    ]);
    $admin1Token = (string) $admin1Login['body']['data']['access_token'];
    $admin1Id = (int) $admin1Login['body']['data']['user']['id'];

    // Self-lockout & last-admin guards reject self-deactivation, self-deletion, and self-demotion (409)
    expect(hardeningSendJson($kernel, 'PUT', '/api/v1/users/' . $admin1Id, ['is_active' => false], $admin1Token)['status'])->toBe(409);
    expect(hardeningSendJson($kernel, 'DELETE', '/api/v1/users/' . $admin1Id, [], $admin1Token)['status'])->toBe(409);
    expect(hardeningSendJson($kernel, 'PUT', '/api/v1/auth/users/' . $admin1Id . '/roles', ['roles' => ['user']], $admin1Token)['status'])->toBe(409);

    // Create a second admin (Admin B) and log Admin B in
    $adminBRes = hardeningSendJson($kernel, 'POST', '/api/v1/users', [
        'name' => 'Admin B',
        'email' => 'admin2@larapix.test',
        'password' => 'AdminSecret123!',
    ], $admin1Token);
    $adminBId = (int) $adminBRes['body']['data']['id'];

    expect(hardeningSendJson($kernel, 'PUT', '/api/v1/auth/users/' . $adminBId . '/roles', ['roles' => ['admin']], $admin1Token)['status'])->toBe(200);

    $adminBLogin = hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'admin2@larapix.test',
        'password' => 'AdminSecret123!',
    ]);
    $adminBToken = (string) $adminBLogin['body']['data']['access_token'];
    expect(hardeningSendJson($kernel, 'GET', '/api/v1/auth/roles', [], $adminBToken)['status'])->toBe(200);

    // Admin A demotes Admin B -> Admin B's existing JWT MUST die immediately (cannot self-re-escalate!)
    expect(hardeningSendJson($kernel, 'PUT', '/api/v1/auth/users/' . $adminBId . '/roles', ['roles' => ['user']], $admin1Token)['status'])->toBe(200);
    expect(hardeningSendJson($kernel, 'PUT', '/api/v1/auth/users/' . $adminBId . '/roles', ['roles' => ['admin']], $adminBToken)['status'])->toBe(401);
    expect(hardeningSendJson($kernel, 'GET', '/api/v1/auth/me', [], $adminBToken)['status'])->toBe(401);

    // Changing role-permission mappings immediately revokes sessions of all users assigned to that role
    $adminBFresh = hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'admin2@larapix.test',
        'password' => 'AdminSecret123!',
    ]);
    $adminBFreshToken = (string) $adminBFresh['body']['data']['access_token'];
    expect(hardeningSendJson($kernel, 'GET', '/api/v1/auth/me', [], $adminBFreshToken)['status'])->toBe(200);

    $app->container()->make(RbacService::class)->syncRolePermissions('user', []);
    expect(hardeningSendJson($kernel, 'GET', '/api/v1/auth/me', [], $adminBFreshToken)['status'])->toBe(401);
});

it('prevents zombie sessions on reactivation, throttles change-password, and purges pending OTPs on password change', function (): void {
    $app = hardeningBootApp(['otp.enabled' => false]);
    $app->container()->make(SeederRunner::class)->run(DatabaseSeeder::class);
    hardeningSeedAdmin($app);
    $kernel = $app->container()->make(HttpKernel::class);

    $adminToken = (string) hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'admin@larapix.test',
        'password' => 'AdminSecret123!',
    ])['body']['data']['access_token'];

    $alice = hardeningSendJson($kernel, 'POST', '/api/v1/users', [
        'name' => 'Alice Zombie',
        'email' => 'zombie@larapix.test',
        'password' => 'SecretPass123!',
    ], $adminToken);
    $aliceId = (int) $alice['body']['data']['id'];

    $login = hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'zombie@larapix.test',
        'password' => 'SecretPass123!',
    ]);
    $oldAccess = (string) $login['body']['data']['access_token'];
    $oldRefresh = (string) $login['cookies']['larapix_rt']->getValue();

    // Seed a pending OTP for Alice
    $otps = $app->container()->make(OtpRepositoryInterface::class);
    $emailHash = hash('sha256', 'zombie@larapix.test');
    $otps->upsert($emailHash, password_hash('123456', PASSWORD_BCRYPT), time() + 300, time() + 60);

    // Deactivate then reactivate Alice -> old sessions & pending OTPs MUST NOT resurrect!
    expect(hardeningSendJson($kernel, 'PUT', '/api/v1/users/' . $aliceId, ['is_active' => false], $adminToken)['status'])->toBe(200);
    expect($otps->findByEmailHash($emailHash))->toBeNull();
    expect(hardeningSendJson($kernel, 'PUT', '/api/v1/users/' . $aliceId, ['is_active' => true], $adminToken)['status'])->toBe(200);
    expect(hardeningSendJson($kernel, 'GET', '/api/v1/auth/me', [], $oldAccess)['status'])->toBe(401);
    expect(hardeningSendJson($kernel, 'POST', '/api/v1/auth/refresh', [], null, ['larapix_rt' => $oldRefresh])['status'])->toBe(401);

    // Fresh login -> change-password purges pending OTPs and enforces throttle:5,60
    $login2 = hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'zombie@larapix.test',
        'password' => 'SecretPass123!',
    ]);
    $access2 = (string) $login2['body']['data']['access_token'];
    $otps->upsert($emailHash, password_hash('654321', PASSWORD_BCRYPT), time() + 300, time() + 60);

    for ($i = 0; $i < 4; $i++) {
        expect(hardeningSendJson($kernel, 'POST', '/api/v1/auth/change-password', [
            'current_password' => 'WrongPassword!',
            'new_password' => 'NewSecretPass456!',
        ], $access2)['status'])->toBe(401);
    }

    // 5th attempt succeeds and deletes pending OTP
    expect(hardeningSendJson($kernel, 'POST', '/api/v1/auth/change-password', [
        'current_password' => 'SecretPass123!',
        'new_password' => 'NewSecretPass456!',
    ], $access2)['status'])->toBe(200);
    expect($otps->findByEmailHash($emailHash))->toBeNull();

    // 6th attempt within window is throttled (429) even with a fresh session for the same user
    $login3 = hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'zombie@larapix.test',
        'password' => 'NewSecretPass456!',
    ]);
    $access3 = (string) $login3['body']['data']['access_token'];
    expect(hardeningSendJson($kernel, 'POST', '/api/v1/auth/change-password', [
        'current_password' => 'NewSecretPass456!',
        'new_password' => 'AnotherSecret789!',
    ], $access3)['status'])->toBe(429);
});

it('detects multi-rotation refresh token replay across full session history and enforces absolute session lifetime', function (): void {
    $app = hardeningBootApp(['refresh_token.ttl' => 1209600, 'refresh_token.max_lifetime' => 2592000]);
    $app->container()->make(UserService::class)->create('History User', 'history@larapix.test', 'SecretPass123!');
    $kernel = $app->container()->make(HttpKernel::class);

    // Login -> R0 (gen 1), rotate -> R1 (gen 2), rotate -> R2 (gen 3)
    $longUa = str_repeat('Mozilla/5.0 ', 100);
    $loginReq = Request::create('/api/v1/auth/login', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_ORIGIN' => 'http://127.0.0.1:8400',
        'HTTP_USER_AGENT' => $longUa,
    ], json_encode(['email' => 'history@larapix.test', 'password' => 'SecretPass123!'], JSON_THROW_ON_ERROR));
    $loginRes = $kernel->handle($loginReq);
    $kernel->terminate($loginReq, $loginRes);

    $r0 = $loginRes->headers->getCookies()[0]->getValue();
    expect(is_string($r0))->toBeTrue();

    // Verify stored user_agent is bounded to <= 512 chars
    $repo = $app->container()->make(RefreshTokenRepositoryInterface::class);
    $sessionRecord = $repo->findByTokenHash(hash('sha256', (string) $r0));
    expect($sessionRecord)->not->toBeNull()
        ->and(mb_strlen((string) $sessionRecord?->userAgent))->toBeLessThanOrEqual(512)
        ->and($sessionRecord?->absoluteExpiresAt)->not->toBeNull();

    $initialAbsolute = $sessionRecord?->absoluteExpiresAt;

    $rot1 = hardeningSendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: ['larapix_rt' => (string) $r0]);
    expect($rot1['status'])->toBe(200);
    $r1 = $rot1['cookies']['larapix_rt']->getValue();

    $rot2 = hardeningSendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: ['larapix_rt' => (string) $r1]);
    expect($rot2['status'])->toBe(200);
    $r2 = $rot2['cookies']['larapix_rt']->getValue();
    $a2 = (string) $rot2['body']['data']['access_token'];

    // absolute_expires_at MUST never be extended on rotation
    $afterRot2 = $repo->findByTokenHash(hash('sha256', (string) $r2));
    expect($afterRot2?->absoluteExpiresAt)->toBe($initialAbsolute)
        ->and($afterRot2?->generation)->toBe(3);

    // Replaying R0 (2 rotations old!) MUST immediately revoke the ENTIRE session even within 30s
    $multiGenReplay = hardeningSendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: ['larapix_rt' => (string) $r0]);
    expect($multiGenReplay['status'])->toBe(401)
        ->and($multiGenReplay['body']['message'])->toContain('reuse detected');

    // Both latest access token A2 and latest refresh token R2 are now dead!
    expect(hardeningSendJson($kernel, 'GET', '/api/v1/auth/me', [], $a2)['status'])->toBe(401);
    expect(hardeningSendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: ['larapix_rt' => (string) $r2])['status'])->toBe(401);

    // Absolute expiration terminates session even if idle expires_at is still far in the future
    $login2 = hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'history@larapix.test',
        'password' => 'SecretPass123!',
    ]);
    $rAbs = $login2['cookies']['larapix_rt']->getValue();
    $absRecord = $repo->findByTokenHash(hash('sha256', (string) $rAbs));

    if ($repo instanceof InMemoryRefreshTokenRepository && $absRecord !== null) {
        $repo->expireSession($absRecord->sessionId, expiresAt: time() + 3600, absoluteExpiresAt: time() - 5);
        expect(hardeningSendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: ['larapix_rt' => (string) $rAbs])['status'])->toBe(401);
    }
});

it('rejects passwords exceeding 72 bytes and returns uniform login errors across missing, invalid, and inactive accounts', function (): void {
    $app = hardeningBootApp();
    $app->container()->make(UserService::class)->create('Inactive User', 'inactive@larapix.test', 'SecretPass123!', isActive: false);
    $kernel = $app->container()->make(HttpKernel::class);

    // 73-byte ASCII password and multibyte >72-byte password both rejected with 422
    expect(hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'inactive@larapix.test',
        'password' => str_repeat('a', 73),
    ])['status'])->toBe(422);

    expect(hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'inactive@larapix.test',
        'password' => str_repeat('é', 40), // 80 bytes in UTF-8
    ])['status'])->toBe(422);

    // Uniform 401 message for missing, wrong password, and inactive account
    $missing = hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', ['email' => 'nobody@larapix.test', 'password' => 'SecretPass123!']);
    $wrongPw = hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', ['email' => 'inactive@larapix.test', 'password' => 'WrongPass123!']);
    $inactive = hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', ['email' => 'inactive@larapix.test', 'password' => 'SecretPass123!']);

    expect($missing['status'])->toBe(401)
        ->and($wrongPw['status'])->toBe(401)
        ->and($inactive['status'])->toBe(401)
        ->and($missing['body']['message'])->toBe('Invalid email or password.')
        ->and($wrongPw['body']['message'])->toBe('Invalid email or password.')
        ->and($inactive['body']['message'])->toBe('Invalid email or password.');
});

it('enforces canonical route rate-limit keys, dual IP+email throttling, fail-closed backend, and bounded memory store', function (): void {
    $app = hardeningBootApp();
    $kernel = $app->container()->make(HttpKernel::class);

    // Mix trailing slashes & percent-encoding across 10 attempts -> MUST share the same bucket and throttle on #11
    $variants = [
        '/api/v1/auth/login',
        '/api/v1/auth/login/',
        '/api/v1/auth/login///',
        '/api/v1/auth/%6cogin',
        '/api/v1/auth/l%6fgin',
    ];

    for ($i = 0; $i < 10; $i++) {
        $uri = $variants[$i % count($variants)];
        $res = hardeningSendJson($kernel, 'POST', $uri, ['email' => 'victim@larapix.test', 'password' => 'WrongPass123!']);
        expect($res['status'])->toBe(401);
    }

    // 11th request even from a DIFFERENT IP targeting the SAME normalized email hits the email bucket (429)!
    $diffIpReq = Request::create('/api/v1/auth/login', 'POST', [], [], [], [
        'REMOTE_ADDR' => '198.51.100.77',
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_ORIGIN' => 'http://127.0.0.1:8400',
    ], json_encode(['email' => '  VICTIM@larapix.test ', 'password' => 'WrongPass123!'], JSON_THROW_ON_ERROR));
    $diffIpRes = $kernel->handle($diffIpReq);
    $kernel->terminate($diffIpReq, $diffIpRes);
    expect($diffIpRes->getStatusCode())->toBe(429);

    // Bounded InMemoryRateLimiterStore never evicts active buckets and fails closed when saturated
    $memStore = new InMemoryRateLimiterStore(maxBuckets: 2);
    expect($memStore->hit('k1', 60)['attempts'])->toBe(1)
        ->and($memStore->hit('k2', 60)['attempts'])->toBe(1)
        ->and($memStore->hit('k3', 60)['attempts'])->toBe(PHP_INT_MAX)
        ->and($memStore->hit('k1', 60)['attempts'])->toBe(2);

    // Failing rate-limit backend fails closed with 503 on auth endpoints
    $app->container()->instance(RateLimiterStoreInterface::class, new class implements RateLimiterStoreInterface {
        public function hit(string $key, int $decaySeconds): array
        {
            throw new RuntimeException('Redis unreachable');
        }

        public function clear(string $key): void {}
    });
    $failClosed = hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', ['email' => 'a@b.c', 'password' => 'SecretPass123!']);
    expect($failClosed['status'])->toBe(503);
});

it('fails fast when RATE_LIMIT_STORE=redis without active Redis and executes atomic Lua in RedisRateLimiterStore', function (): void {
    $previous = getenv('RATE_LIMIT_STORE');
    putenv('RATE_LIMIT_STORE=redis');
    $_ENV['RATE_LIMIT_STORE'] = 'redis';
    $_SERVER['RATE_LIMIT_STORE'] = 'redis';

    try {
        /** @var Application $app */
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        expect(static fn() => $app->withoutEnvLoading()->boot(RuntimeMode::Http))
            ->toThrow(LifecycleException::class, 'FEATURE_REDIS=true');
    } finally {
        if ($previous === false) {
            putenv('RATE_LIMIT_STORE');
            unset($_ENV['RATE_LIMIT_STORE'], $_SERVER['RATE_LIMIT_STORE']);
        } else {
            putenv('RATE_LIMIT_STORE=' . $previous);
            $_ENV['RATE_LIMIT_STORE'] = $previous;
            $_SERVER['RATE_LIMIT_STORE'] = $previous;
        }
    }

    // Verify RedisRateLimiterStore executes atomic Lua script with 1 key and parses {attempts, ttl}
    $captured = [];
    $fakeRedis = new class ($captured) implements RedisClientInterface {
        private int $counter = 0;

        /** @param list<array{script: string, args: list<int|string>, numKeys: int}> $captured */
        public function __construct(private array &$captured) {}

        public function get(string $key): ?string
        {
            return null;
        }

        public function set(string $key, string $value, ?int $ttlSeconds = null): bool
        {
            return true;
        }

        public function delete(string $key): bool
        {
            return true;
        }

        public function exists(string $key): bool
        {
            return false;
        }

        public function ping(): bool
        {
            return true;
        }

        public function evalScript(string $script, array $args = [], int $numKeys = 0): mixed
        {
            $this->captured[] = ['script' => $script, 'args' => $args, 'numKeys' => $numKeys];
            $this->counter++;

            return [$this->counter, (int) ($args[1] ?? 60)];
        }

        public function disconnect(): void {}
    };

    $store = new RedisRateLimiterStore($fakeRedis);
    $hit1 = $store->hit('abc', 60);
    $hit2 = $store->hit('abc', 60);

    expect($hit1['attempts'])->toBe(1)
        ->and($hit2['attempts'])->toBe(2)
        ->and($captured)->toHaveCount(2)
        ->and($captured[0]['numKeys'])->toBe(1)
        ->and($captured[0]['script'])->toContain("redis.call('INCR'");
});

it('disables PHP object deserialization in FileStore, sweeps expired files, and clears nested cache dirs via cache:clear', function (): void {
    $tempRoot = sys_get_temp_dir() . '/larapix-cache-sec-' . bin2hex(random_bytes(4));
    mkdir($tempRoot . '/storage/cache', 0750, true);
    mkdir($tempRoot . '/config', 0750, true);
    mkdir($tempRoot . '/bootstrap', 0750, true);
    file_put_contents($tempRoot . '/storage/cache/.gitkeep', '');
    file_put_contents($tempRoot . '/config/app.php', "<?php return ['name' => 'CacheSec', 'env' => 'testing', 'debug' => false, 'timezone' => 'UTC'];");
    file_put_contents($tempRoot . '/bootstrap/modules.php', '<?php return [];');

    try {
        $config = new ConfigRepository([
            'cache' => [
                'default' => 'file',
                'stores' => [
                    'file' => ['driver' => 'file', 'path' => $tempRoot . '/storage/cache'],
                ],
            ],
        ]);

        $manager = new CacheManager($config, $tempRoot);
        $manager->put('scalar_ok', ['attempts' => 3], 60);
        expect($manager->get('scalar_ok'))->toBe(['attempts' => 3]);

        // Serialized PHP object must NOT be instantiated on read (serializableClasses: false -> __PHP_Incomplete_Class)
        $manager->put('obj_test', new stdClass(), 60);
        expect($manager->get('obj_test'))->toBeInstanceOf(__PHP_Incomplete_Class::class);

        // Expired file GC sweeps expired artifacts
        $expiredDir = $tempRoot . '/storage/cache/aa/bb';
        mkdir($expiredDir, 0750, true);
        $expiredFile = $expiredDir . '/expiredkey';
        file_put_contents($expiredFile, str_pad((string) (time() - 10), 10, '0', STR_PAD_LEFT) . serialize('old'));
        $limiter = new CacheRateLimiterStore($manager, gcIntervalHits: 0);
        expect($limiter->garbageCollect())->toBeGreaterThanOrEqual(1)
            ->and(is_file($expiredFile))->toBeFalse();

        // cache:clear removes nested FileStore entries while preserving .gitkeep
        $app = (new Application($tempRoot))->withoutEnvLoading();
        $app->boot(RuntimeMode::Console);
        $tester = new CommandTester(new CacheClearCommand($app));
        expect($tester->execute([]))->toBe(Command::SUCCESS)
            ->and($manager->get('scalar_ok'))->toBeNull()
            ->and(is_file($tempRoot . '/storage/cache/.gitkeep'))->toBeTrue();
    } finally {
        hardeningRemoveDir($tempRoot);
    }
});

it('fails closed across non-local environments, enforces RFC 7518 JWT key lengths, secures 0600 files, and expands redaction', function (): void {
    // Only local and testing are development environments
    expect(Env::isDevelopmentEnvironment('local'))->toBeTrue()
        ->and(Env::isDevelopmentEnvironment(' LOCAL '))->toBeTrue()
        ->and(Env::isDevelopmentEnvironment('testing'))->toBeTrue()
        ->and(Env::isDevelopmentEnvironment('staging'))->toBeFalse()
        ->and(Env::isDevelopmentEnvironment('prod'))->toBeFalse()
        ->and(Env::isDevelopmentEnvironment('production'))->toBeFalse()
        ->and(Env::isDevelopmentEnvironment('development'))->toBeFalse()
        ->and(Env::isDevelopmentEnvironment(''))->toBeFalse()
        ->and(Env::isDevelopmentEnvironment('unknown'))->toBeFalse();

    // Staging fails closed for LogOtpDelivery, cookie Secure, and default CORS allowlist
    $prevEnv = $_ENV;
    $prevServer = $_SERVER;

    try {
        foreach (['APP_ENV' => 'STAGING', 'AUTH_REFRESH_COOKIE_SECURE' => 'false'] as $k => $v) {
            putenv($k . '=' . $v);
            $_ENV[$k] = $v;
            $_SERVER[$k] = $v;
        }
        putenv('CORS_ALLOWED_ORIGINS');
        unset($_ENV['CORS_ALLOWED_ORIGINS'], $_SERVER['CORS_ALLOWED_ORIGINS']);

        /** @var array<string, mixed> $authCfg */
        $authCfg = require dirname(__DIR__, 2) . '/config/auth.php';
        /** @var array<string, mixed> $httpCfg */
        $httpCfg = require dirname(__DIR__, 2) . '/config/http.php';

        expect($authCfg['refresh_token']['cookie']['secure'])->toBeTrue()
            ->and($httpCfg['cors']['allowed_origins'])->toBe('');
    } finally {
        $_ENV = $prevEnv;
        $_SERVER = $prevServer;
        putenv('APP_ENV=testing');
        putenv('AUTH_REFRESH_COOKIE_SECURE');
        putenv('CORS_ALLOWED_ORIGINS');
    }

    // Strict env rejects AUTH_STATEFUL_ACCESS_TOKEN=false at bootstrap
    $prevStateful = getenv('AUTH_STATEFUL_ACCESS_TOKEN');
    $prevAppEnv = getenv('APP_ENV');
    $prevJwt = getenv('JWT_SECRET');
    $prevRateStore = getenv('RATE_LIMIT_STORE');
    $prevCacheStore = getenv('CACHE_STORE');
    putenv('APP_ENV=staging');
    $_ENV['APP_ENV'] = 'staging';
    $_SERVER['APP_ENV'] = 'staging';
    putenv('CACHE_STORE=file');
    $_ENV['CACHE_STORE'] = 'file';
    $_SERVER['CACHE_STORE'] = 'file';
    putenv('RATE_LIMIT_STORE=cache');
    $_ENV['RATE_LIMIT_STORE'] = 'cache';
    $_SERVER['RATE_LIMIT_STORE'] = 'cache';
    putenv('AUTH_STATEFUL_ACCESS_TOKEN=false');
    $_ENV['AUTH_STATEFUL_ACCESS_TOKEN'] = 'false';
    $_SERVER['AUTH_STATEFUL_ACCESS_TOKEN'] = 'false';
    putenv('JWT_SECRET=' . str_repeat('a', 64));
    $_ENV['JWT_SECRET'] = str_repeat('a', 64);
    $_SERVER['JWT_SECRET'] = str_repeat('a', 64);

    try {
        /** @var Application $stagingApp */
        $stagingApp = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        expect(static fn() => $stagingApp->withoutEnvLoading()->boot(RuntimeMode::Http))
            ->toThrow(LifecycleException::class, 'AUTH_STATEFUL_ACCESS_TOKEN');
    } finally {
        foreach ([
            'APP_ENV' => $prevAppEnv,
            'CACHE_STORE' => $prevCacheStore,
            'RATE_LIMIT_STORE' => $prevRateStore,
            'AUTH_STATEFUL_ACCESS_TOKEN' => $prevStateful,
            'JWT_SECRET' => $prevJwt,
        ] as $k => $v) {
            if ($v === false) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            } else {
                putenv($k . '=' . $v);
                $_ENV[$k] = $v;
                $_SERVER[$k] = $v;
            }
        }
    }

    // RFC 7518 minimum key lengths per HMAC algorithm
    expect(static fn() => (new FirebaseJwtTokenService(str_repeat('a', 31), 'HS256'))->validateConfiguration())
        ->toThrow(ConfigurationException::class, '32');
    expect(static fn() => (new FirebaseJwtTokenService(str_repeat('a', 47), 'HS384'))->validateConfiguration())
        ->toThrow(ConfigurationException::class, '48');
    expect(static fn() => (new FirebaseJwtTokenService(str_repeat('a', 63), 'HS512'))->validateConfiguration())
        ->toThrow(ConfigurationException::class, '64');
    (new FirebaseJwtTokenService(str_repeat('a', 64), 'HS512'))->validateConfiguration();

    // EnvFileWriter creates .env with 0600 permissions
    $tempEnvDir = sys_get_temp_dir() . '/larapix-env-perm-' . bin2hex(random_bytes(4));
    mkdir($tempEnvDir, 0750, true);

    try {
        $exit = EnvFileWriter::writeKey($tempEnvDir, 'JWT_SECRET', str_repeat('a', 64), true, new BufferedOutput());
        expect($exit)->toBe(Command::SUCCESS)
            ->and(fileperms($tempEnvDir . '/.env') & 0777)->toBe(0600);
    } finally {
        hardeningRemoveDir($tempEnvDir);
    }

    // SensitiveDataRedactor redacts expanded keys and inline Bearer tokens
    /** @var array<string, mixed> $logCfg */
    $logCfg = require dirname(__DIR__, 2) . '/config/logging.php';
    /** @var list<string> $keys */
    $keys = is_array($logCfg['redacted_keys'] ?? null) ? $logCfg['redacted_keys'] : [];
    $redactor = new SensitiveDataRedactor($keys);
    $record = new LogRecord(
        datetime: new DateTimeImmutable(),
        channel: 'larapix',
        level: Level::Info,
        message: 'Auth failed for Bearer eyJhbGciOiJIUzI1NiJ9.payload.sig',
        context: [
            'otp_code' => '123456',
            'turnstile_token' => 'cf-token',
            'cookie' => 'larapix_rt=secret',
            'jwt_secret' => 'super-secret',
            'password_hash' => '$2y$12$hash',
            'safe' => 'visible',
        ],
    );
    $clean = $redactor($record);
    expect($clean->message)->toBe('Auth failed for Bearer [REDACTED]')
        ->and($clean->context['otp_code'])->toBe('[REDACTED]')
        ->and($clean->context['turnstile_token'])->toBe('[REDACTED]')
        ->and($clean->context['cookie'])->toBe('[REDACTED]')
        ->and($clean->context['jwt_secret'])->toBe('[REDACTED]')
        ->and($clean->context['password_hash'])->toBe('[REDACTED]')
        ->and($clean->context['safe'])->toBe('visible');
});

it('hardens FormRequest, HEAD responses, 5xx redaction, PageParams overflow, LocalStorageDriver symlinks, QueueWorker, and ScheduleRegistry', function (): void {
    $app = hardeningBootApp();
    $app->container()->make(SeederRunner::class)->run(DatabaseSeeder::class);
    hardeningSeedAdmin($app);
    $kernel = $app->container()->make(HttpKernel::class);

    // 1. FormRequest rejects credentials passed via URL query string (422) and rejects malformed JSON (400)
    $queryCredReq = Request::create('/api/v1/auth/login?email=admin@larapix.test&password=AdminSecret123!', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_ORIGIN' => 'http://127.0.0.1:8400',
    ], '{}');
    $queryCredRes = $kernel->handle($queryCredReq);
    $kernel->terminate($queryCredReq, $queryCredRes);
    expect($queryCredRes->getStatusCode())->toBe(422);

    $badJsonReq = Request::create('/api/v1/auth/login', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_ORIGIN' => 'http://127.0.0.1:8400',
    ], '{not-valid-json');
    $badJsonRes = $kernel->handle($badJsonReq);
    $kernel->terminate($badJsonReq, $badJsonRes);
    expect($badJsonRes->getStatusCode())->toBe(400);

    // 2. HEAD /nonexistent returns 404 with empty body (RFC 9110)
    $headReq = Request::create('/nonexistent', 'HEAD');
    $headRes = $kernel->handle($headReq);
    $kernel->terminate($headReq, $headRes);
    expect($headRes->getStatusCode())->toBe(404)
        ->and((string) $headRes->getContent())->toBe('');

    // 3. 5xx HttpException errors array is redacted when debug=false
    $renderer = new ExceptionRenderer(new RequestContext(), new NullLogger(), debug: false);
    $err5xx = $renderer->render(new HttpException(500, 'SQL failed', ['sql' => ['SELECT * FROM secrets']]));
    $errBody = json_decode((string) $err5xx->getContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($err5xx->getStatusCode())->toBe(500)
        ->and($errBody['message'])->toBe('Internal server error')
        ->and(array_key_exists('errors', $errBody))->toBeFalse();

    // 4. PageParams rejects integer overflow and excessive offset with 422 (never HTTP 500 TypeError)
    $adminToken = (string) hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'admin@larapix.test',
        'password' => 'AdminSecret123!',
    ])['body']['data']['access_token'];

    expect(hardeningSendJson($kernel, 'GET', '/api/v1/users?page=922337203685477580&per_page=100', [], $adminToken)['status'])->toBe(422);
    expect(hardeningSendJson($kernel, 'GET', '/api/v1/users?page=50000&per_page=100', [], $adminToken)['status'])->toBe(422);

    // 5. LocalStorageDriver rejects symlinks in file and directory components
    $storageRoot = sys_get_temp_dir() . '/larapix-fs-sym-' . bin2hex(random_bytes(4));
    $outsideFile = sys_get_temp_dir() . '/larapix-outside-' . bin2hex(random_bytes(4)) . '.txt';
    mkdir($storageRoot, 0750, true);
    file_put_contents($outsideFile, 'top-secret');
    symlink($outsideFile, $storageRoot . '/escape.txt');
    symlink(sys_get_temp_dir(), $storageRoot . '/dirlink');

    try {
        $driver = new LocalStorageDriver($storageRoot);
        expect(static fn() => $driver->get('escape.txt'))->toThrow(InvalidArgumentException::class, 'Symbolic links');
        expect(static fn() => $driver->put('dirlink/pwned.txt', 'x'))->toThrow(InvalidArgumentException::class, 'Symbolic links');
        expect($driver->files())->toBe([]);
        expect($driver->put('safe/hello.txt', 'world'))->toBeTrue()
            ->and($driver->get('safe/hello.txt'))->toBe('world');
    } finally {
        @unlink($storageRoot . '/escape.txt');
        @unlink($storageRoot . '/dirlink');
        @unlink($outsideFile);
        hardeningRemoveDir($storageRoot);
    }

    // 6. QueueWorker forgets scoped container instances between jobs
    $adapter = new \Larapix\Core\Application\ContainerAdapter();
    $adapter->scoped(ScopedMarker::class, static fn(): ScopedMarker => new ScopedMarker());
    $queue = new InMemoryQueueDriver();
    $seenObjects = [];
    for ($i = 0; $i < 2; $i++) {
        $queue->dispatch(new class ($adapter, $seenObjects) implements JobInterface {
            /** @param list<ScopedMarker> $seenObjects */
            public function __construct(
                private readonly \Larapix\Core\Application\ContainerAdapter $container,
                private array &$seenObjects,
            ) {}

            public function handle(): void
            {
                $this->seenObjects[] = $this->container->make(ScopedMarker::class);
            }
        });
    }
    $worker = new QueueWorker($queue, new ResettableRegistry(), new NullLogger(), $adapter);
    expect($worker->work())->toBe(2)
        ->and($seenObjects)->toHaveCount(2)
        ->and($seenObjects[0])->not->toBe($seenObjects[1]);

    // 7. ScheduleRegistry isolates task exceptions and cleans up scoped instances in finally
    $schedAdapter = new \Larapix\Core\Application\ContainerAdapter();
    $schedAdapter->scoped(ScopedMarker::class, static fn(): ScopedMarker => new ScopedMarker());
    $registry = new ScheduleRegistry(new NullLogger(), new ResettableRegistry(), $schedAdapter);
    $schedObjects = [];

    $registry->call('failing-task', '* * * * *', static function () use ($schedAdapter, &$schedObjects): void {
        $schedObjects[] = $schedAdapter->make(ScopedMarker::class);

        throw new RuntimeException('Task 1 boom');
    });
    $registry->call('healthy-task', '* * * * *', static function () use ($schedAdapter, &$schedObjects): void {
        $schedObjects[] = $schedAdapter->make(ScopedMarker::class);
    });

    $ran = $registry->runDue(new DateTimeImmutable('2026-12-28 10:00:00'));
    expect($ran)->toBe(['healthy-task'])
        ->and($schedObjects)->toHaveCount(2)
        ->and($schedObjects[0])->not->toBe($schedObjects[1]);
});

it('enforces strict 0s refresh replay default, accurate absolute lifetime < idle TTL, and fail-closed rate-limit/scheduler locks', function (): void {
    // 1. Challenge #7: absolute lifetime shorter than idle TTL MUST cap effective expiry (never inflated via max())
    $shortAbsApp = hardeningBootApp([
        'refresh_token.ttl' => 1209600,        // 14 days idle
        'refresh_token.max_lifetime' => 3600,  // 1 hour absolute
        'refresh_token.reuse_grace_seconds' => 0,
    ]);
    $shortAbsApp->container()->make(UserService::class)->create('Abs Cap', 'abscap@larapix.test', 'SecretPass123!');
    $kernel = $shortAbsApp->container()->make(HttpKernel::class);

    $nowBefore = time();
    $login = hardeningSendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'abscap@larapix.test',
        'password' => 'SecretPass123!',
    ]);
    $r0 = (string) $login['cookies']['larapix_rt']->getValue();
    $repo = $shortAbsApp->container()->make(RefreshTokenRepositoryInterface::class);
    $rec = $repo->findByTokenHash(hash('sha256', $r0));

    expect($rec)->not->toBeNull()
        ->and($rec?->absoluteExpiresAt)->toBeLessThanOrEqual($nowBefore + 3605)
        ->and($rec?->expiresAt)->toBeLessThanOrEqual($nowBefore + 3605);

    // 2. Challenge #4: default 0s grace IMMEDIATELY revokes session even 0s after rotation
    $rot1 = hardeningSendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: ['larapix_rt' => $r0]);
    expect($rot1['status'])->toBe(200);
    $r1 = (string) $rot1['cookies']['larapix_rt']->getValue();
    $a1 = (string) $rot1['body']['data']['access_token'];

    $immediateReplay = hardeningSendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: ['larapix_rt' => $r0]);
    expect($immediateReplay['status'])->toBe(401)
        ->and($immediateReplay['body']['message'])->toContain('reuse detected');
    expect(hardeningSendJson($kernel, 'GET', '/api/v1/auth/me', [], $a1)['status'])->toBe(401);
    expect(hardeningSendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: ['larapix_rt' => $r1])['status'])->toBe(401);

    // Strict env rejects ANY non-zero AUTH_REFRESH_REUSE_GRACE_SECONDS (even 1s),
    // rejects AUTH_REFRESH_MAX_LIFETIME < 60 at bootstrap, rejects RATE_LIMIT_STORE=memory in strict env,
    // and rejects RATE_LIMIT_STORE=cache + CACHE_STORE=array at bootstrap.
    $savedEnv = [];
    foreach ([
        'APP_ENV',
        'CACHE_STORE',
        'RATE_LIMIT_STORE',
        'AUTH_REFRESH_REUSE_GRACE_SECONDS',
        'AUTH_REFRESH_MAX_LIFETIME',
        'JWT_SECRET',
    ] as $envKey) {
        $savedEnv[$envKey] = getenv($envKey);
    }

    $setEnv = static function (array $vars): void {
        foreach ($vars as $k => $v) {
            if ($v === null) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            } else {
                putenv($k . '=' . $v);
                $_ENV[$k] = $v;
                $_SERVER[$k] = $v;
            }
        }
    };

    try {
        // 2a. Strict env rejects AUTH_REFRESH_REUSE_GRACE_SECONDS=1 (must be 0)
        $setEnv([
            'APP_ENV' => 'staging',
            'CACHE_STORE' => 'file',
            'RATE_LIMIT_STORE' => 'cache',
            'AUTH_REFRESH_REUSE_GRACE_SECONDS' => '1',
            'AUTH_REFRESH_MAX_LIFETIME' => '2592000',
            'JWT_SECRET' => str_repeat('b', 64),
        ]);
        /** @var Application $strictGraceApp */
        $strictGraceApp = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        expect(static fn() => $strictGraceApp->withoutEnvLoading()->boot(RuntimeMode::Http))
            ->toThrow(LifecycleException::class, 'AUTH_REFRESH_REUSE_GRACE_SECONDS must be 0');

        // 2b. Bootstrap rejects AUTH_REFRESH_MAX_LIFETIME < 60 (never silently inflated)
        $setEnv([
            'APP_ENV' => 'staging',
            'CACHE_STORE' => 'file',
            'RATE_LIMIT_STORE' => 'cache',
            'AUTH_REFRESH_REUSE_GRACE_SECONDS' => '0',
            'AUTH_REFRESH_MAX_LIFETIME' => '30',
            'JWT_SECRET' => str_repeat('b', 64),
        ]);
        /** @var Application $shortMaxLifeApp */
        $shortMaxLifeApp = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        expect(static fn() => $shortMaxLifeApp->withoutEnvLoading()->boot(RuntimeMode::Http))
            ->toThrow(LifecycleException::class, 'AUTH_REFRESH_MAX_LIFETIME must be at least 60 seconds');

        // Also rejects 1..59 in testing env (never silently inflated)
        $setEnv([
            'APP_ENV' => 'testing',
            'CACHE_STORE' => 'array',
            'RATE_LIMIT_STORE' => 'memory',
            'AUTH_REFRESH_REUSE_GRACE_SECONDS' => '0',
            'AUTH_REFRESH_MAX_LIFETIME' => '30',
            'JWT_SECRET' => str_repeat('b', 64),
        ]);
        /** @var Application $testingShortLifeApp */
        $testingShortLifeApp = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        expect(static fn() => $testingShortLifeApp->withoutEnvLoading()->boot(RuntimeMode::Http))
            ->toThrow(LifecycleException::class, 'at least 60 seconds');

        // 2c. Strict env rejects RATE_LIMIT_STORE=memory
        $setEnv([
            'APP_ENV' => 'staging',
            'CACHE_STORE' => 'file',
            'RATE_LIMIT_STORE' => 'memory',
            'AUTH_REFRESH_REUSE_GRACE_SECONDS' => '0',
            'AUTH_REFRESH_MAX_LIFETIME' => '2592000',
            'JWT_SECRET' => str_repeat('b', 64),
        ]);
        /** @var Application $memStrictApp */
        $memStrictApp = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        expect(static fn() => $memStrictApp->withoutEnvLoading()->boot(RuntimeMode::Http))
            ->toThrow(LifecycleException::class, 'RATE_LIMIT_STORE=memory');

        // 2d. Any env rejects RATE_LIMIT_STORE=cache paired with process-local CACHE_STORE=array
        $setEnv([
            'APP_ENV' => 'testing',
            'CACHE_STORE' => 'array',
            'RATE_LIMIT_STORE' => 'cache',
            'AUTH_REFRESH_REUSE_GRACE_SECONDS' => '0',
            'AUTH_REFRESH_MAX_LIFETIME' => '2592000',
            'JWT_SECRET' => str_repeat('b', 64),
        ]);
        /** @var Application $arrayCacheRateApp */
        $arrayCacheRateApp = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        expect(static fn() => $arrayCacheRateApp->withoutEnvLoading()->boot(RuntimeMode::Http))
            ->toThrow(LifecycleException::class, 'process-local "array" cache store');
    } finally {
        foreach ($savedEnv as $k => $v) {
            if ($v === false) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            } else {
                putenv($k . '=' . $v);
                $_ENV[$k] = $v;
                $_SERVER[$k] = $v;
            }
        }
    }

    // Direct RefreshTokenService honors exact operator-configured maxLifetimeSeconds without silent inflation
    $directUsers = new InMemoryUserRepository();
    $directRbac = new InMemoryRbacRepository();
    $directRefreshRepo = new InMemoryRefreshTokenRepository($directUsers);
    $directService = new \App\Modules\Auth\RefreshTokens\RefreshTokenService(
        refreshTokens: $directRefreshRepo,
        credentialsProvider: $directUsers,
        rbac: $directRbac,
        tokens: new FirebaseJwtTokenService(str_repeat('c', 64)),
        logger: new NullLogger(),
        ttlSeconds: 3600,
        maxLifetimeSeconds: 30,
    );
    $nowDirect = time();
    $issuedDirect = $directService->createSession(new \App\Modules\Auth\AuthIdentity(1, 'direct@larapix.test', 'Direct', [], []));
    $directRec = $directRefreshRepo->findByTokenHash(hash('sha256', (string) $issuedDirect->refreshToken));
    expect($directRec?->absoluteExpiresAt)->toBeLessThanOrEqual($nowDirect + 32)
        ->and($directRec?->expiresAt)->toBeLessThanOrEqual($nowDirect + 32);

    // 3. CacheRateLimiterStore fails closed on both non-LockProvider and process-local ArrayStore
    $nonLockCache = new class implements \Larapix\Core\Contracts\CacheInterface {
        public function get(string $key, mixed $default = null): mixed
        {
            return $default;
        }

        public function put(string $key, mixed $value, int $ttlSeconds = 3600): bool
        {
            return true;
        }

        public function has(string $key): bool
        {
            return false;
        }

        public function forget(string $key): bool
        {
            return true;
        }

        public function clear(): bool
        {
            return true;
        }

        public function remember(string $key, int $ttlSeconds, Closure $callback): mixed
        {
            return $callback();
        }
    };
    $unlockedLimiter = new CacheRateLimiterStore($nonLockCache);
    expect(static fn() => $unlockedLimiter->hit('test-key', 60))
        ->toThrow(ConfigurationException::class, 'LockProvider');

    $arrayCacheManager = new CacheManager(new ConfigRepository([
        'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
    ]), dirname(__DIR__, 2));
    $arrayLimiter = new CacheRateLimiterStore($arrayCacheManager);
    expect(static fn() => $arrayLimiter->hit('test-key', 60))
        ->toThrow(ConfigurationException::class, 'ArrayStore is process-local');

    // 4. ScheduleRegistry fails closed on missing cache AND on process-local ArrayStore
    $ranWithoutLock = false;
    $noCacheScheduler = new ScheduleRegistry(new NullLogger(), new ResettableRegistry());
    $noCacheScheduler->call('exclusive-job', '* * * * *', static function () use (&$ranWithoutLock): void {
        $ranWithoutLock = true;
    }, withoutOverlapping: true);
    expect($noCacheScheduler->runDue(new DateTimeImmutable('2026-12-28 12:00:00')))->toBe([])
        ->and($ranWithoutLock)->toBeFalse();

    $arraySchedulerRuns = 0;
    $arrayScheduler = new ScheduleRegistry(new NullLogger(), new ResettableRegistry(), null, $arrayCacheManager);
    $arrayScheduler->call('exclusive-array', '* * * * *', static function () use (&$arraySchedulerRuns): void {
        $arraySchedulerRuns++;
    }, withoutOverlapping: true);
    expect($arrayScheduler->runDue(new DateTimeImmutable('2026-12-28 12:00:00')))->toBe([])
        ->and($arraySchedulerRuns)->toBe(0);

    // With a cross-process FileStore CacheManager, withoutOverlapping executes when free and skips when locked
    $schedLockDir = sys_get_temp_dir() . '/larapix-sched-lock-' . bin2hex(random_bytes(4));
    mkdir($schedLockDir, 0750, true);

    try {
        $fileLockCache = new CacheManager(new ConfigRepository([
            'cache' => ['default' => 'file', 'stores' => ['file' => ['driver' => 'file', 'path' => $schedLockDir]]],
        ]), dirname(__DIR__, 2));
        $lockedRuns = 0;
        $lockedScheduler = new ScheduleRegistry(new NullLogger(), new ResettableRegistry(), null, $fileLockCache);
        $lockedScheduler->call('exclusive-locked', '* * * * *', static function () use (&$lockedRuns): void {
            $lockedRuns++;
        }, withoutOverlapping: true);

        /** @var \Illuminate\Contracts\Cache\LockProvider $store */
        $store = $fileLockCache->store()->getStore();
        $heldLock = $store->lock('scheduler:task:' . sha1('exclusive-locked'), 60);
        expect($heldLock->get())->toBeTrue();

        try {
            expect($lockedScheduler->runDue(new DateTimeImmutable('2026-12-28 12:00:00')))->toBe([])
                ->and($lockedRuns)->toBe(0);
        } finally {
            $heldLock->release();
        }

        expect($lockedScheduler->runDue(new DateTimeImmutable('2026-12-28 12:00:00')))->toBe(['exclusive-locked'])
            ->and($lockedRuns)->toBe(1);
    } finally {
        hardeningRemoveDir($schedLockDir);
    }

    // 5. RedisExtension::boot() fails closed outside local/testing when REDIS_PASSWORD is missing
    $strictRedisApp = hardeningBootApp();
    $strictRedisApp->config()->set('app.env', 'production');
    $strictRedisExt = new \Larapix\Extensions\Redis\RedisExtension();
    $strictRedisContext = new \Larapix\Core\Extension\ExtensionContext(
        application: $strictRedisApp,
        runtimeMode: RuntimeMode::Http,
        extensionConfig: ['enabled' => true, 'host' => 'redis', 'port' => 6379, 'password' => null],
    );
    expect(static fn() => $strictRedisExt->boot($strictRedisContext))
        ->toThrow(ConfigurationException::class, 'REDIS_PASSWORD');

    // 6. Base docker-compose.yml never defaults CORS_ALLOWED_ORIGINS to wildcard '*'
    $baseCompose = (string) file_get_contents(dirname(__DIR__, 2) . '/docker-compose.yml');
    expect($baseCompose)->toContain('CORS_ALLOWED_ORIGINS: ${CORS_ALLOWED_ORIGINS:-}')
        ->and($baseCompose)->not->toContain('CORS_ALLOWED_ORIGINS: ${CORS_ALLOWED_ORIGINS:-*}');
});
