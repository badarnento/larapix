<?php

declare(strict_types=1);

use App\Modules\Auth\AuthIdentity;
use App\Modules\Auth\AuthSessionInvalidator;
use App\Modules\Auth\InvalidCredentialsException;
use App\Modules\Auth\LcobucciJwtTokenService;
use App\Modules\Auth\LoginService;
use App\Modules\Auth\Otp\LogOtpDelivery;
use App\Modules\Auth\Otp\OtpDeliveryInterface;
use App\Modules\Auth\Otp\OtpException;
use App\Modules\Auth\Otp\OtpService;
use App\Modules\Auth\Otp\TurnstileVerifierInterface;
use App\Modules\Auth\Rbac\RbacService;
use App\Modules\Auth\Rbac\RbacUserNotFoundException;
use App\Modules\Auth\RbacRepositoryInterface;
use App\Modules\Auth\RefreshTokens\InvalidRefreshTokenException;
use App\Modules\Auth\RefreshTokens\RefreshTokenService;
use App\Modules\Auth\UserCredentials;
use App\Modules\Auth\UserCredentialsProviderInterface;
use App\Modules\User\UserEntity;
use App\Modules\User\UserRepositoryInterface;
use App\Modules\User\UserService;
use Illuminate\Database\QueryException;
use Larapix\Core\Application\ConfigRepository;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Contracts\ResettableInterface;
use Larapix\Core\Http\ExceptionRenderer;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Middleware\TrustedProxiesMiddleware;
use Larapix\Core\Http\RequestContext;
use Larapix\Core\Http\ResettableRegistry;
use Larapix\Core\Services\BcryptPasswordHasher;
use Larapix\Core\Services\CacheManager;
use Larapix\Core\Services\CacheRateLimiterStore;
use Larapix\Extensions\Scheduler\ScheduleRegistry;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\Fixtures\InMemoryOtpRepository;
use Tests\Fixtures\InMemoryRbacRepository;
use Tests\Fixtures\InMemoryRefreshTokenRepository;
use Tests\Fixtures\InMemoryTransactionManager;
use Tests\Fixtures\InMemoryUserRepository;

it('rejects legacy sessions with NULL absolute_expires_at in strict mode on both access and refresh', function (): void {
    $users = new InMemoryUserRepository();
    $rbac = new InMemoryRbacRepository();
    $rbac->seedDefaults();
    $user = $users->create('Legacy User', 'legacy@larapix.test', (new BcryptPasswordHasher(4))->hash('SecretPass123!'), true);
    $rbac->syncUserRoles($user->id, ['user']);

    $strictRepo = new InMemoryRefreshTokenRepository($users, requireAbsoluteExpiry: true);
    $tokens = new LcobucciJwtTokenService(str_repeat('a', 64));
    $service = new RefreshTokenService(
        refreshTokens: $strictRepo,
        credentialsProvider: $users,
        rbac: $rbac,
        tokens: $tokens,
        logger: new NullLogger(),
        ttlSeconds: 3600,
        maxLifetimeSeconds: 3600,
        requireAbsoluteExpiry: true,
    );

    $identity = new AuthIdentity($user->id, $user->email, $user->name, ['user'], []);
    $sid = \Larapix\Core\Application\Uuid::generate();
    $access = $tokens->issue($identity, $sid);
    $plainRefresh = bin2hex(random_bytes(32));

    // Simulate a legacy row upgraded without absolute_expires_at (NULL)
    $strictRepo->create(
        userId: $user->id,
        sessionId: $sid,
        tokenHash: hash('sha256', $plainRefresh),
        accessTokenHash: hash('sha256', $access->accessToken),
        expiresAt: time() + 3600,
        absoluteExpiresAt: null,
    );

    // Stateful access guard MUST reject NULL absolute_expires_at in strict mode
    expect($strictRepo->findActiveByAccessToken($sid, $user->id, hash('sha256', $access->accessToken)))->toBeNull();

    // Refresh MUST reject AND revoke the legacy session instead of extending idle expiry
    expect(static fn() => $service->refresh($plainRefresh))
        ->toThrow(InvalidRefreshTokenException::class, 'expired');
    expect($strictRepo->findByTokenHash(hash('sha256', $plainRefresh))?->isRevoked())->toBeTrue();
});

it('binds OTP challenges to user_id and invalidates pending OTPs upon email reassignment', function (): void {
    $hasher = new BcryptPasswordHasher(4);
    $users = new InMemoryUserRepository();
    $rbac = new InMemoryRbacRepository();
    $rbac->seedDefaults();
    $otps = new InMemoryOtpRepository();
    $refreshRepo = new InMemoryRefreshTokenRepository($users);
    $invalidator = new AuthSessionInvalidator($refreshRepo, $otps, $users);
    $userService = new UserService($users, $hasher, $rbac, 'user', $invalidator, new InMemoryTransactionManager());

    $userA = $userService->create('User A', 'shared@larapix.test', 'SecretPass123!');
    $userB = $userService->create('User B', 'userb@larapix.test', 'SecretPass123!');

    $capturedCode = '';
    $delivery = new class ($capturedCode) implements OtpDeliveryInterface {
        public function __construct(private string &$capturedCode) {}

        public function send(string $email, string $code, int $ttlSeconds, string $recipientName): void
        {
            $this->capturedCode = $code;
        }
    };

    $otpService = new OtpService($otps, $delivery, $hasher, new NullLogger(), enabled: true);
    $refreshService = new RefreshTokenService($refreshRepo, $users, $rbac, new LcobucciJwtTokenService(str_repeat('b', 64)), new NullLogger(), otps: $otps);
    $turnstile = new class implements TurnstileVerifierInterface {
        public function verify(?string $token, ?string $remoteIp = null): void {}
    };
    $loginService = new LoginService($users, $rbac, $hasher, $refreshService, $otpService, $turnstile, false, new InMemoryTransactionManager());

    // 1. User A initiates OTP for shared@larapix.test -> changing User A's email revokes that pending OTP
    $loginService->login('shared@larapix.test', 'SecretPass123!');
    expect($capturedCode)->not->toBe('')
        ->and($otps->findByEmailHash(hash('sha256', 'shared@larapix.test'))?->userId)->toBe($userA->id);

    $userService->update($userA->id, email: 'usera-new@larapix.test');
    expect($otps->findByEmailHash(hash('sha256', 'shared@larapix.test')))->toBeNull();

    // 2. Even if an OTP row exists bound to User A while User B now owns shared@larapix.test, verifyOtp MUST reject it
    $userService->update($userB->id, email: 'shared@larapix.test');
    $otps->upsert(hash('sha256', 'shared@larapix.test'), $hasher->hash('654321'), time() + 300, time() + 60, $userA->id);

    expect(static fn() => $loginService->verifyOtp('shared@larapix.test', '654321'))
        ->toThrow(OtpException::class);
});

it('re-verifies credentials and reads fresh roles inside the locked user transaction during login', function (): void {
    $hasher = new BcryptPasswordHasher(4);
    $oldHash = $hasher->hash('OldPassword123!');
    $newHash = $hasher->hash('NewPassword456!');

    // Simulate a password change completing between authenticateCredentials() and issueSessionFor()
    $mutatingCredentials = new class ($oldHash, $newHash) implements UserCredentialsProviderInterface {
        private int $reads = 0;

        public function __construct(private string $oldHash, private string $newHash) {}

        public function findCredentialsByEmail(string $email): ?UserCredentials
        {
            return new UserCredentials(1, $email, 'Race User', $this->oldHash, true);
        }

        public function findCredentialsById(int|string $id): ?UserCredentials
        {
            $this->reads++;

            return new UserCredentials(1, 'race@larapix.test', 'Race User', $this->newHash, true);
        }

        public function updatePasswordHash(int|string $id, string $passwordHash): bool
        {
            return true;
        }
    };

    $rbac = new InMemoryRbacRepository();
    $rbac->seedDefaults();
    $refreshRepo = new InMemoryRefreshTokenRepository($mutatingCredentials);
    $refreshService = new RefreshTokenService($refreshRepo, $mutatingCredentials, $rbac, new LcobucciJwtTokenService(str_repeat('c', 64)), new NullLogger());
    $otpService = new OtpService(new InMemoryOtpRepository(), new LogOtpDelivery(new NullLogger(), 'testing'), $hasher, new NullLogger(), enabled: false);
    $turnstile = new class implements TurnstileVerifierInterface {
        public function verify(?string $token, ?string $remoteIp = null): void {}
    };
    $loginService = new LoginService($mutatingCredentials, $rbac, $hasher, $refreshService, $otpService, $turnstile, false, new InMemoryTransactionManager());

    // Password changed mid-login -> LoginService MUST refuse to issue a post-revocation session
    expect(static fn() => $loginService->login('race@larapix.test', 'OldPassword123!'))
        ->toThrow(InvalidCredentialsException::class);
    expect($refreshRepo->countActiveForUser(1))->toBe(0);
});

it('acquires privilege-mutation lock before reading the target user in UserService::delete()', function (): void {
    $events = [];

    $spyUsers = new class ($events) implements UserRepositoryInterface {
        /** @param list<string> $events */
        public function __construct(private array &$events) {}

        public function list(int $limit = 50, int $offset = 0): array
        {
            return [];
        }

        public function count(): int
        {
            return 1;
        }

        public function findById(int $id): ?UserEntity
        {
            $this->events[] = 'findById';

            return new UserEntity($id, 'Target', 'target@larapix.test', true);
        }

        public function findByEmail(string $email): ?UserEntity
        {
            return null;
        }

        public function create(string $name, string $email, string $passwordHash, bool $isActive = true): UserEntity
        {
            return new UserEntity(1, $name, $email, $isActive);
        }

        public function update(int $id, ?string $name = null, ?string $email = null, ?bool $isActive = null): ?UserEntity
        {
            return null;
        }

        public function delete(int $id): bool
        {
            $this->events[] = 'delete';

            return true;
        }
    };

    $spyRbac = new class ($events) implements RbacRepositoryInterface {
        /** @param list<string> $events */
        public function __construct(private array &$events) {}

        public function lockPrivilegeMutation(): void
        {
            $this->events[] = 'lockPrivilegeMutation';
        }

        public function listRoles(): array
        {
            return [];
        }

        public function getRolesForUser(int|string $userId): array
        {
            return ['user'];
        }

        public function getPermissionsForUser(int|string $userId): array
        {
            return [];
        }

        public function findMissingRoles(array $roleSlugs): array
        {
            return [];
        }

        public function findMissingPermissions(array $permissionSlugs): array
        {
            return [];
        }

        public function syncUserRoles(int|string $userId, array $roleSlugs): void {}

        public function syncRolePermissions(string $roleSlug, array $permissionSlugs): void {}

        public function getUserIdsForRole(string $roleSlug): array
        {
            return [];
        }

        public function countActiveUsersWithPermission(string $permissionSlug, int|string|null $excludingUserId = null): int
        {
            return 2;
        }

        public function assignRoleToUser(int|string $userId, string $roleSlug): void {}

        public function seedDefaults(): void {}
    };

    $service = new UserService($spyUsers, new BcryptPasswordHasher(4), $spyRbac, 'user', null, new InMemoryTransactionManager());
    $service->delete(2, actorUserId: 1);

    expect($events)->toBe(['lockPrivilegeMutation', 'findById', 'delete']);
});

it('protects cookie-issuing login and verify-otp endpoints with Origin checks while preserving native body transport', function (): void {
    // 1. Default cookie transport rejects missing or untrusted Origin on /login and /verify-otp with 403
    $cookieApp = hardeningBootApp(['refresh_token.transport' => 'cookie']);
    $cookieApp->container()->make(UserService::class)->create('Origin User', 'origin@larapix.test', 'SecretPass123!');
    $cookieKernel = $cookieApp->container()->make(HttpKernel::class);

    $noOriginLogin = hardeningSendJson($cookieKernel, 'POST', '/api/v1/auth/login', [
        'email' => 'origin@larapix.test',
        'password' => 'SecretPass123!',
    ], originHeaders: []);
    expect($noOriginLogin['status'])->toBe(403);

    $evilOriginLogin = hardeningSendJson($cookieKernel, 'POST', '/api/v1/auth/login', [
        'email' => 'origin@larapix.test',
        'password' => 'SecretPass123!',
    ], originHeaders: ['HTTP_ORIGIN' => 'https://evil.example']);
    expect($evilOriginLogin['status'])->toBe(403);

    $evilVerifyOtp = hardeningSendJson($cookieKernel, 'POST', '/api/v1/auth/verify-otp', [
        'email' => 'origin@larapix.test',
        'otp' => '123456',
    ], originHeaders: ['HTTP_ORIGIN' => 'https://evil.example']);
    expect($evilVerifyOtp['status'])->toBe(403);

    // Trusted Origin succeeds
    $trustedLogin = hardeningSendJson($cookieKernel, 'POST', '/api/v1/auth/login', [
        'email' => 'origin@larapix.test',
        'password' => 'SecretPass123!',
    ], originHeaders: ['HTTP_ORIGIN' => 'http://127.0.0.1:8400']);
    expect($trustedLogin['status'])->toBe(200);

    // 2. Native body transport allows headerless login without Origin
    $bodyApp = hardeningBootApp(['refresh_token.transport' => 'body']);
    $bodyApp->container()->make(UserService::class)->create('Native User', 'native@larapix.test', 'SecretPass123!');
    $bodyKernel = $bodyApp->container()->make(HttpKernel::class);

    $nativeLogin = hardeningSendJson($bodyKernel, 'POST', '/api/v1/auth/login', [
        'email' => 'native@larapix.test',
        'password' => 'SecretPass123!',
    ], originHeaders: []);
    expect($nativeLogin['status'])->toBe(200);
});

it('rejects REMOTE_ADDR and non-IP/CIDR TrustedProxies entries in strict environments', function (): void {
    try {
        $strictRemoteAddr = new ConfigRepository([
            'app' => ['env' => 'production'],
            'http' => ['trusted_proxies' => ['proxies' => 'REMOTE_ADDR']],
        ]);
        expect(static fn() => TrustedProxiesMiddleware::configureFromConfig($strictRemoteAddr))
            ->toThrow(ConfigurationException::class, 'REMOTE_ADDR');

        $strictBadCidr = new ConfigRepository([
            'app' => ['env' => 'staging'],
            'http' => ['trusted_proxies' => ['proxies' => '10.0.0.0/99']],
        ]);
        expect(static fn() => TrustedProxiesMiddleware::configureFromConfig($strictBadCidr))
            ->toThrow(ConfigurationException::class, '10.0.0.0/99');

        $strictValid = new ConfigRepository([
            'app' => ['env' => 'production'],
            'http' => ['trusted_proxies' => ['proxies' => '10.0.0.0/8, 2001:db8::/32']],
        ]);
        TrustedProxiesMiddleware::configureFromConfig($strictValid);
        expect(SymfonyRequest::getTrustedProxies())->toBe(['10.0.0.0/8', '2001:db8::/32']);
    } finally {
        SymfonyRequest::setTrustedProxies([], TrustedProxiesMiddleware::DEFAULT_HEADERS);
    }
});

it('never leaks DB QueryException as 404 or logs raw SQL bindings', function (): void {
    // 1. RbacService throws RbacUserNotFoundException (not generic RuntimeException)
    $rbacService = new RbacService(
        new InMemoryRbacRepository(),
        new InMemoryUserRepository(),
    );
    expect(static fn() => $rbacService->syncUserRoles(999999, ['user']))
        ->toThrow(RbacUserNotFoundException::class);

    // 2. ExceptionRenderer sanitizes QueryException messages & bindings in logs and HTTP response
    $testHandler = new TestHandler();
    $logger = new Logger('audit-test', [$testHandler]);
    $renderer = new ExceptionRenderer(new RequestContext(), $logger, debug: false);

    $pdoErr = new PDOException('SQLSTATE[23505]: duplicate key value', 23505);
    $pdoErr->errorInfo = ['23505', 7, 'duplicate key'];
    $queryEx = new QueryException('pgsql', 'SELECT * FROM credentials.users WHERE secret = ?', ['top-secret-password'], $pdoErr);

    $response = $renderer->render($queryEx);
    $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

    expect($response->getStatusCode())->toBe(500)
        ->and($body['message'])->toBe('Internal server error')
        ->and($testHandler->getRecords())->toHaveCount(1)
        ->and($testHandler->getRecords()[0]->message)->toBe('Database query failed.')
        ->and($testHandler->getRecords()[0]->context['sqlstate'])->toBe('23505')
        ->and(json_encode($testHandler->getRecords()[0]->toArray()))->not->toContain('top-secret-password');
});

it('fails closed when CacheRateLimiterStore::put returns false and aborts scheduler batch when reset fails', function (): void {
    // 1. CacheRateLimiterStore fails closed when put() returns false
    $tempDir = sys_get_temp_dir() . '/larapix-ro-cache-' . bin2hex(random_bytes(4));
    mkdir($tempDir, 0750, true);

    try {
        $config = new ConfigRepository([
            'cache' => ['default' => 'file', 'stores' => ['file' => ['driver' => 'file', 'path' => $tempDir]]],
        ]);
        $cache = new CacheManager($config, dirname(__DIR__, 2));
        $limiter = new CacheRateLimiterStore($cache, gcIntervalHits: 0);

        // Pre-create a directory at the exact FileStore target file path so put() returns false
        // reliably across all OS users (including root in containers).
        $keyHash = sha1('ratelimit:blocked-write');
        $blockingDir = $tempDir . '/' . substr($keyHash, 0, 2) . '/' . substr($keyHash, 2, 2) . '/' . $keyHash;
        mkdir($blockingDir, 0750, true);

        set_error_handler(static fn(): bool => true);
        try {
            expect(static fn() => $limiter->hit('blocked-write', 60))
                ->toThrow(RuntimeException::class, 'Failed to persist rate-limit counter');
        } finally {
            restore_error_handler();
        }
    } finally {
        hardeningRemoveDir($tempDir);
    }

    // 2. ScheduleRegistry propagates resetAll() failure after releasing lock so remaining tasks do not run
    $schedDir = sys_get_temp_dir() . '/larapix-sched-reset-' . bin2hex(random_bytes(4));
    mkdir($schedDir, 0750, true);

    try {
        $fileCache = new CacheManager(new ConfigRepository([
            'cache' => ['default' => 'file', 'stores' => ['file' => ['driver' => 'file', 'path' => $schedDir]]],
        ]), dirname(__DIR__, 2));

        $resettables = new ResettableRegistry();
        $resettables->register(new class implements ResettableInterface {
            public function reset(): void
            {
                throw new RuntimeException('DB rollback failed');
            }
        });

        $secondTaskRan = false;
        $registry = new ScheduleRegistry(new NullLogger(), $resettables, null, $fileCache);
        $registry->call('first-task', '* * * * *', static fn() => null, withoutOverlapping: true);
        $registry->call('second-task', '* * * * *', static function () use (&$secondTaskRan): void {
            $secondTaskRan = true;
        });

        expect(static fn() => $registry->runDue(new DateTimeImmutable('2026-12-28 12:00:00')))
            ->toThrow(RuntimeException::class, 'DB rollback failed');

        // Second task MUST NOT have executed, and lock on first-task MUST have been released
        expect($secondTaskRan)->toBeFalse();
        /** @var \Illuminate\Contracts\Cache\LockProvider $store */
        $store = $fileCache->store()->getStore();
        $reacquire = $store->lock('scheduler:task:' . sha1('first-task'), 60);
        expect($reacquire->get())->toBeTrue();
        $reacquire->release();
    } finally {
        hardeningRemoveDir($schedDir);
    }
});
