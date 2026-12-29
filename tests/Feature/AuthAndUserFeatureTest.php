<?php

declare(strict_types=1);

use App\Modules\Auth\AuthIdentity;
use App\Modules\Auth\LcobucciJwtTokenService;
use App\Modules\Auth\Otp\LogOtpDelivery;
use App\Modules\Auth\Otp\OtpDeliveryInterface;
use App\Modules\Auth\Otp\OtpRepositoryInterface;
use App\Modules\Auth\Otp\TurnstileException;
use App\Modules\Auth\Otp\TurnstileVerifierInterface;
use App\Modules\Auth\RbacRepositoryInterface;
use App\Modules\Auth\RefreshTokens\RefreshTokenRepositoryInterface;
use App\Modules\Auth\UserCredentialsProviderInterface;
use App\Modules\User\UserRepositoryInterface;
use Database\Seeders\DatabaseSeeder;
use Larapix\Core\Application\Application;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Contracts\TransactionManagerInterface;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Database\MigrationRunner;
use Larapix\Core\Database\SeederRunner;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Request;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\InMemoryOtpRepository;
use Tests\Fixtures\InMemoryRbacRepository;
use Tests\Fixtures\InMemoryRefreshTokenRepository;
use Tests\Fixtures\InMemoryTransactionManager;
use Tests\Fixtures\InMemoryUserRepository;

/**
 * @param  array<string, mixed>  $authConfigOverrides
 */
function bootAuthUserHttpApp(array $authConfigOverrides = []): Application
{
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()->boot(RuntimeMode::Http);

    foreach ($authConfigOverrides as $key => $value) {
        $app->config()->set('auth.' . $key, $value);
    }

    if (extension_loaded('pdo_sqlite')) {
        $app->container()->make(MigrationRunner::class)->migrate();
        $app->container()->make(RbacRepositoryInterface::class)->seedDefaults();
    } else {
        $memoryRepo = new InMemoryUserRepository();
        $memoryRbac = new InMemoryRbacRepository();
        $memoryRefresh = new InMemoryRefreshTokenRepository($memoryRepo);
        $memoryOtps = new InMemoryOtpRepository();

        $app->container()->instance(UserRepositoryInterface::class, $memoryRepo);
        $app->container()->instance(UserCredentialsProviderInterface::class, $memoryRepo);
        $app->container()->instance(RbacRepositoryInterface::class, $memoryRbac);
        $app->container()->instance(RefreshTokenRepositoryInterface::class, $memoryRefresh);
        $app->container()->instance(OtpRepositoryInterface::class, $memoryOtps);
        $app->container()->instance(TransactionManagerInterface::class, new InMemoryTransactionManager());
    }

    return $app;
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $originHeaders
 * @param  array<string, string>  $cookies
 * @return array{
 *     status: int,
 *     body: mixed,
 *     raw: string,
 *     response: Response,
 *     cookies: array<string, Cookie>
 * }
 */
function sendJson(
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

function provisionTestAdmin(Application $app, string $email = 'admin@larapix.test', string $password = 'AdminSecret123!'): void
{
    $rbac = $app->container()->make(RbacRepositoryInterface::class);
    $rbac->seedDefaults();
    $admin = $app->container()->make(\App\Modules\User\UserService::class)->create('Test Admin', $email, $password);
    $rbac->syncUserRoles($admin->id, ['admin']);
}

function backdatePreviousRefreshRotation(Application $app, string $previousPlainToken, int $secondsAgo): void
{
    $hash = hash('sha256', $previousPlainToken);
    $repo = $app->container()->make(RefreshTokenRepositoryInterface::class);

    if ($repo instanceof InMemoryRefreshTokenRepository) {
        $repo->backdateRotatedAt($hash, $secondsAgo);

        return;
    }

    $db = $app->container()->make(DatabaseManager::class);
    $backdated = gmdate('Y-m-d H:i:s', time() - $secondsAgo);
    $db->connection()
        ->table($db->table(\Larapix\Core\Database\SchemaResolver::CREDENTIALS, 'refresh_sessions'))
        ->where('previous_token_hash', $hash)
        ->update(['rotated_at' => $backdated]);
    $db->connection()
        ->table($db->table(\Larapix\Core\Database\SchemaResolver::CREDENTIALS, 'refresh_token_history'))
        ->where('token_hash', $hash)
        ->update(['consumed_at' => $backdated]);
}

it('executes full User CRUD, RBAC, HttpOnly cookie sessions, and instant revocation on deactivation', function (): void {
    $app = bootAuthUserHttpApp();
    $app->container()->make(SeederRunner::class)->run(DatabaseSeeder::class);
    provisionTestAdmin($app);
    $kernel = $app->container()->make(HttpKernel::class);

    // 0. Unauthenticated POST /api/v1/users MUST fail closed with 401
    expect(sendJson($kernel, 'POST', '/api/v1/users', [
        'name' => 'Anon',
        'email' => 'anon@example.com',
        'password' => 'SecretPass123!',
    ])['status'])->toBe(401);

    // Provisioned Admin logs in first to manage users
    $adminLogin = sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'admin@larapix.test',
        'password' => 'AdminSecret123!',
    ]);
    expect($adminLogin['status'])->toBe(200);
    $adminToken = (string) $adminLogin['body']['data']['access_token'];

    // 1. Admin creates least-privilege user (gets `user` role with NO global users.read permission)
    $created = sendJson($kernel, 'POST', '/api/v1/users', [
        'name' => 'Alice Doe',
        'email' => 'alice@example.com',
        'password' => 'SecretPass123!',
    ], $adminToken);

    expect($created['status'])->toBe(201)
        ->and($created['body']['success'])->toBeTrue()
        ->and($created['body']['data']['email'])->toBe('alice@example.com')
        ->and(array_key_exists('password', $created['body']['data']))->toBeFalse();

    $userId = (int) $created['body']['data']['id'];

    // 2. Duplicate email returns 409 Conflict
    $duplicate = sendJson($kernel, 'POST', '/api/v1/users', [
        'name' => 'Alice Clone',
        'email' => 'ALICE@example.com',
        'password' => 'SecretPass123!',
    ], $adminToken);
    expect($duplicate['status'])->toBe(409);

    // 3. Invalid login returns 401
    $badLogin = sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'alice@example.com',
        'password' => 'WrongPassword!',
    ]);
    expect($badLogin['status'])->toBe(401);

    // 4. Default cookie mode: login returns Bearer JWT + user summary, NO refresh_token in JSON, and sets HttpOnly cookie
    $aliceLogin = sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'alice@example.com',
        'password' => 'SecretPass123!',
    ]);
    $rtCookie = $aliceLogin['cookies']['larapix_rt'] ?? null;

    expect($aliceLogin['status'])->toBe(200)
        ->and($aliceLogin['body']['data']['token_type'])->toBe('Bearer')
        ->and($aliceLogin['body']['data']['access_token'])->toBeString()
        ->and($aliceLogin['body']['data']['user']['email'])->toBe('alice@example.com')
        ->and($aliceLogin['body']['data']['user']['roles'])->toBe(['user'])
        ->and(array_key_exists('refresh_token', $aliceLogin['body']['data']))->toBeFalse()
        ->and($rtCookie)->toBeInstanceOf(Cookie::class)
        ->and($rtCookie?->isHttpOnly())->toBeTrue()
        ->and($rtCookie?->getPath())->toBe('/api/v1/auth')
        ->and($rtCookie?->getSameSite())->toBe(Cookie::SAMESITE_LAX);

    $aliceToken = (string) $aliceLogin['body']['data']['access_token'];

    // 5. Protected /auth/me works for standard user with zero global directory permissions
    $me = sendJson($kernel, 'GET', '/api/v1/auth/me', [], $aliceToken);
    expect($me['status'])->toBe(200)
        ->and($me['body']['data']['id'])->toBe($userId)
        ->and($me['body']['data']['email'])->toBe('alice@example.com')
        ->and($me['body']['data']['roles'])->toBe(['user'])
        ->and($me['body']['data']['permissions'])->toBe([]);

    // 6. Standard user is denied global directory reads as well as write/delete/roles (403)
    expect(sendJson($kernel, 'GET', '/api/v1/users', [], $aliceToken)['status'])->toBe(403);
    expect(sendJson($kernel, 'GET', '/api/v1/users/' . $userId, [], $aliceToken)['status'])->toBe(403);
    expect(sendJson($kernel, 'POST', '/api/v1/users', ['name' => 'X', 'email' => 'x@example.com', 'password' => 'SecretPass123!'], $aliceToken)['status'])->toBe(403);
    expect(sendJson($kernel, 'PUT', '/api/v1/users/' . $userId, ['name' => 'Forbidden'], $aliceToken)['status'])->toBe(403);
    expect(sendJson($kernel, 'DELETE', '/api/v1/users/' . $userId, [], $aliceToken)['status'])->toBe(403);
    expect(sendJson($kernel, 'GET', '/api/v1/auth/roles', [], $aliceToken)['status'])->toBe(403);

    // 7. Admin reads paginated users & roles cleanly
    $expectedKeys = ['id', 'name', 'email', 'is_active', 'created_at', 'updated_at'];

    $listed = sendJson($kernel, 'GET', '/api/v1/users?page=1&per_page=1', [], $adminToken);
    expect($listed['status'])->toBe(200)
        ->and($listed['body']['data'])->toHaveCount(1)
        ->and($listed['body']['meta']['pagination'])->toBe([
            'page' => 1,
            'per_page' => 1,
            'total' => 2,
            'last_page' => 2,
            'has_more' => true,
        ])
        ->and(array_keys($listed['body']['data'][0]))->toBe($expectedKeys);

    $shown = sendJson($kernel, 'GET', '/api/v1/users/' . $userId, [], $adminToken);
    expect($shown['status'])->toBe(200)
        ->and($shown['body']['data']['name'])->toBe('Alice Doe')
        ->and(array_keys($shown['body']['data']))->toBe($expectedKeys);

    $rolesRes = sendJson($kernel, 'GET', '/api/v1/auth/roles', [], $adminToken);
    expect($rolesRes['status'])->toBe(200)
        ->and($rolesRes['body']['data'])->toHaveCount(2);

    // Unknown role assignment returns 422
    $badRole = sendJson($kernel, 'PUT', '/api/v1/auth/users/' . $userId . '/roles', [
        'roles' => ['nonexistent-role'],
    ], $adminToken);
    expect($badRole['status'])->toBe(422);

    // 8. Admin update checks: single lookup, unchanged email, duplicate email 409, missing 404
    $bob = sendJson($kernel, 'POST', '/api/v1/users', [
        'name' => 'Bob Smith',
        'email' => 'bob@example.com',
        'password' => 'SecretPass123!',
    ], $adminToken);
    expect($bob['status'])->toBe(201);

    $repo = $app->container()->make(UserRepositoryInterface::class);

    if ($repo instanceof InMemoryUserRepository) {
        $repo->findByIdCalls = 0;
        $repo->findByEmailCalls = 0;
        $repo->updateCalls = 0;
    }

    $updated = sendJson($kernel, 'PUT', '/api/v1/users/' . $userId, ['name' => 'Alice Updated'], $adminToken);
    expect($updated['status'])->toBe(200)
        ->and($updated['body']['data']['name'])->toBe('Alice Updated')
        ->and(array_keys($updated['body']['data']))->toBe($expectedKeys);

    if ($repo instanceof InMemoryUserRepository) {
        expect($repo->findByIdCalls)->toBe(0)
            ->and($repo->findByEmailCalls)->toBe(0)
            ->and($repo->updateCalls)->toBe(1);
    }

    // Unchanged email (normalized case) succeeds
    $sameEmail = sendJson($kernel, 'PUT', '/api/v1/users/' . $userId, ['email' => 'ALICE@example.com'], $adminToken);
    expect($sameEmail['status'])->toBe(200)
        ->and($sameEmail['body']['data']['email'])->toBe('alice@example.com');

    // Duplicate email owned by another user returns 409 Conflict
    $conflict = sendJson($kernel, 'PUT', '/api/v1/users/' . $userId, ['email' => 'bob@example.com'], $adminToken);
    expect($conflict['status'])->toBe(409);

    // Missing user update returns 404 Not Found
    $missingUpdate = sendJson($kernel, 'PUT', '/api/v1/users/999999', ['name' => 'Ghost'], $adminToken);
    expect($missingUpdate['status'])->toBe(404);

    // Deactivating account IMMEDIATELY revokes Alice's active sessions & returns generic 401 on login (no inactive oracle)
    $deactivated = sendJson($kernel, 'PUT', '/api/v1/users/' . $userId, ['is_active' => false], $adminToken);
    expect($deactivated['status'])->toBe(200)
        ->and($deactivated['body']['data']['is_active'])->toBeFalse();

    expect(sendJson($kernel, 'GET', '/api/v1/auth/me', [], $aliceToken)['status'])->toBe(401);

    $inactiveLogin = sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'alice@example.com',
        'password' => 'SecretPass123!',
    ]);
    expect($inactiveLogin['status'])->toBe(401)
        ->and($inactiveLogin['body']['message'])->toBe('Invalid email or password.');

    // Admin deletes user -> RFC-compliant empty 204
    $deleted = sendJson($kernel, 'DELETE', '/api/v1/users/' . $userId, [], $adminToken);
    expect($deleted['status'])->toBe(204)
        ->and($deleted['raw'])->toBe('');

    $missing = sendJson($kernel, 'GET', '/api/v1/users/' . $userId, [], $adminToken);
    expect($missing['status'])->toBe(404);
});

it('rotates refresh cookies in-place, honors local/testing opt-in reuse grace window, evicts oldest session beyond AUTH_MAX_SESSIONS=2, and supports expired-Bearer logout', function (): void {
    $app = bootAuthUserHttpApp(['refresh_token.reuse_grace_seconds' => 30]);
    $app->container()->make(SeederRunner::class)->run(DatabaseSeeder::class);
    provisionTestAdmin($app);
    $kernel = $app->container()->make(HttpKernel::class);

    $adminToken = (string) sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'admin@larapix.test',
        'password' => 'AdminSecret123!',
    ])['body']['data']['access_token'];

    $alice = sendJson($kernel, 'POST', '/api/v1/users', [
        'name' => 'Alice Refresh',
        'email' => 'alice-refresh@example.com',
        'password' => 'SecretPass123!',
    ], $adminToken);
    $aliceId = (int) $alice['body']['data']['id'];

    // Initial login produces pre-role-change session
    $initialLogin = sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'alice-refresh@example.com',
        'password' => 'SecretPass123!',
    ]);
    $preRoleAccess = (string) $initialLogin['body']['data']['access_token'];
    $preRoleRefresh = (string) $initialLogin['cookies']['larapix_rt']->getValue();

    // Promote Alice to `admin` via RBAC endpoint -> immediately invalidates prior sessions
    $synced = sendJson($kernel, 'PUT', '/api/v1/auth/users/' . $aliceId . '/roles', [
        'roles' => ['admin'],
    ], $adminToken);
    expect($synced['status'])->toBe(200)
        ->and($synced['body']['data']['roles'])->toBe(['admin']);
    expect(sendJson($kernel, 'GET', '/api/v1/auth/me', [], $preRoleAccess)['status'])->toBe(401);
    expect(sendJson($kernel, 'POST', '/api/v1/auth/refresh', [], null, ['larapix_rt' => $preRoleRefresh])['status'])->toBe(401);

    // Fresh login produces access token A1 (with `admin` permissions) + HttpOnly cookie R1
    $login1 = sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'alice-refresh@example.com',
        'password' => 'SecretPass123!',
    ]);
    $a1 = (string) $login1['body']['data']['access_token'];
    $r1 = (string) $login1['cookies']['larapix_rt']->getValue();

    // Strict cookie mode ignores refresh_token in body when cookie is absent
    expect(sendJson($kernel, 'POST', '/api/v1/auth/refresh', ['refresh_token' => $r1])['status'])->toBe(401);

    // Refresh via cookie R1 -> rotates in-place to R2 + A2
    $refreshed = sendJson($kernel, 'POST', '/api/v1/auth/refresh', [], null, ['larapix_rt' => $r1]);
    expect($refreshed['status'])->toBe(200)
        ->and(array_key_exists('refresh_token', $refreshed['body']['data']))->toBeFalse()
        ->and(array_key_exists('user', $refreshed['body']['data']))->toBeFalse();

    $r2 = (string) $refreshed['cookies']['larapix_rt']->getValue();
    $a2 = (string) $refreshed['body']['data']['access_token'];
    expect($r2)->not->toBe($r1);

    // Instant revocation: previous access token A1 is immediately invalidated after rotation; A2 works with admin permissions
    expect(sendJson($kernel, 'GET', '/api/v1/auth/me', [], $a1)['status'])->toBe(401);
    expect(sendJson($kernel, 'GET', '/api/v1/auth/roles', [], $a2)['status'])->toBe(200);

    // GRACE WINDOW (<= 30s): replaying R1 within 30s returns 401 WITHOUT revoking active session R2/A2
    $graceReplay = sendJson($kernel, 'POST', '/api/v1/auth/refresh', [], null, ['larapix_rt' => $r1]);
    expect($graceReplay['status'])->toBe(401);
    expect(sendJson($kernel, 'GET', '/api/v1/auth/me', [], $a2)['status'])->toBe(200);

    // PAST GRACE WINDOW (> 30s): replaying R1 revokes the entire session (both R2 and A2 die immediately!)
    backdatePreviousRefreshRotation($app, $r1, 60);
    $reuseAttack = sendJson($kernel, 'POST', '/api/v1/auth/refresh', [], null, ['larapix_rt' => $r1]);
    expect($reuseAttack['status'])->toBe(401)
        ->and($reuseAttack['body']['message'])->toContain('reuse detected');

    expect(sendJson($kernel, 'GET', '/api/v1/auth/me', [], $a2)['status'])->toBe(401);
    expect(sendJson($kernel, 'POST', '/api/v1/auth/refresh', [], null, ['larapix_rt' => $r2])['status'])->toBe(401);

    // AUTH_MAX_SESSIONS=2: login S1, S2 (both active), S3 -> S1 evicted immediately while S2 & S3 remain active
    $s1 = sendJson($kernel, 'POST', '/api/v1/auth/login', ['email' => 'alice-refresh@example.com', 'password' => 'SecretPass123!']);
    $s2 = sendJson($kernel, 'POST', '/api/v1/auth/login', ['email' => 'alice-refresh@example.com', 'password' => 'SecretPass123!']);
    $s3 = sendJson($kernel, 'POST', '/api/v1/auth/login', ['email' => 'alice-refresh@example.com', 'password' => 'SecretPass123!']);

    $aS1 = (string) $s1['body']['data']['access_token'];
    $rS1 = (string) $s1['cookies']['larapix_rt']->getValue();
    $aS2 = (string) $s2['body']['data']['access_token'];
    $rS2 = (string) $s2['cookies']['larapix_rt']->getValue();
    $aS3 = (string) $s3['body']['data']['access_token'];
    $rS3 = (string) $s3['cookies']['larapix_rt']->getValue();

    expect(sendJson($kernel, 'GET', '/api/v1/auth/me', [], $aS1)['status'])->toBe(401);
    expect(sendJson($kernel, 'POST', '/api/v1/auth/refresh', [], null, ['larapix_rt' => $rS1])['status'])->toBe(401);
    expect(sendJson($kernel, 'GET', '/api/v1/auth/me', [], $aS2)['status'])->toBe(200);
    expect(sendJson($kernel, 'GET', '/api/v1/auth/me', [], $aS3)['status'])->toBe(200);

    // Single-session logout via cookie revokes S2 (and clears cookie) without affecting S3
    $logoutS2 = sendJson($kernel, 'POST', '/api/v1/auth/logout', [], null, ['larapix_rt' => $rS2]);
    expect($logoutS2['status'])->toBe(200)
        ->and($logoutS2['body']['data']['revoked'])->toBeTrue()
        ->and($logoutS2['cookies']['larapix_rt']->getExpiresTime())->toBeLessThan(time());

    expect(sendJson($kernel, 'GET', '/api/v1/auth/me', [], $aS2)['status'])->toBe(401);
    expect(sendJson($kernel, 'GET', '/api/v1/auth/me', [], $aS3)['status'])->toBe(200);

    // Logout using ONLY an EXPIRED Bearer access token (no cookie!) revokes that exact session
    $secret = (string) $app->config()->get('auth.jwt.secret');
    $issuer = $app->config()->string('auth.jwt.issuer', 'larapix');
    $expiredSid = \Larapix\Core\Application\Uuid::generate();
    $jwtConfig = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText($secret));
    $expiredBearer = $jwtConfig->builder(ChainedFormatter::withUnixTimestampDates())
        ->issuedBy($issuer)
        ->relatedTo((string) $aliceId)
        ->issuedAt(new DateTimeImmutable('-3600 seconds'))
        ->canOnlyBeUsedAfter(new DateTimeImmutable('-3600 seconds'))
        ->expiresAt(new DateTimeImmutable('-30 seconds'))
        ->withClaim('sid', $expiredSid)
        ->withClaim('email', 'alice-refresh@example.com')
        ->withClaim('name', 'Alice Refresh')
        ->getToken($jwtConfig->signer(), $jwtConfig->signingKey())
        ->toString();
    $expiredRt = bin2hex(random_bytes(32));
    $app->container()->make(RefreshTokenRepositoryInterface::class)->create(
        userId: $aliceId,
        sessionId: $expiredSid,
        tokenHash: hash('sha256', $expiredRt),
        accessTokenHash: hash('sha256', $expiredBearer),
        expiresAt: time() + 3600,
    );

    $expiredRefresh = bin2hex(random_bytes(32));
    $app->container()->make(RefreshTokenRepositoryInterface::class)->create(
        $aliceId,
        \Larapix\Core\Application\Uuid::generate(),
        hash('sha256', $expiredRefresh),
        hash('sha256', 'expired-session'),
        time() - 60,
    );
    expect(sendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: ['larapix_rt' => $expiredRefresh])['status'])->toBe(401);

    $expiredLogout = sendJson($kernel, 'POST', '/api/v1/auth/logout', [], $expiredBearer);
    expect($expiredLogout['status'])->toBe(200)
        ->and($expiredLogout['body']['data']['revoked'])->toBeTrue();
    expect(sendJson($kernel, 'POST', '/api/v1/auth/refresh', [], null, ['larapix_rt' => $expiredRt])['status'])->toBe(401);

    // Logout-all revokes S3 immediately
    $logoutAll = sendJson($kernel, 'POST', '/api/v1/auth/logout-all', [], $aS3);
    expect($logoutAll['status'])->toBe(200)
        ->and($logoutAll['body']['data']['revoked_sessions'])->toBeGreaterThanOrEqual(1);
    expect(sendJson($kernel, 'GET', '/api/v1/auth/me', [], $aS3)['status'])->toBe(401);
    expect(sendJson($kernel, 'POST', '/api/v1/auth/refresh', [], null, ['larapix_rt' => $rS3])['status'])->toBe(401);

    // Change password revokes active sessions and invalidates active access token immediately
    $sessionC = sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'alice-refresh@example.com',
        'password' => 'SecretPass123!',
    ]);
    $accessC = (string) $sessionC['body']['data']['access_token'];
    $refreshC = (string) $sessionC['cookies']['larapix_rt']->getValue();

    expect(sendJson($kernel, 'POST', '/api/v1/auth/change-password', [
        'current_password' => 'WrongPass999!',
        'new_password' => 'NewSecretPass456!',
    ], $accessC)['status'])->toBe(401);

    expect(sendJson($kernel, 'POST', '/api/v1/auth/change-password', [
        'current_password' => 'SecretPass123!',
        'new_password' => 'SecretPass123!',
    ], $accessC)['status'])->toBe(422);

    $changed = sendJson($kernel, 'POST', '/api/v1/auth/change-password', [
        'current_password' => 'SecretPass123!',
        'new_password' => 'NewSecretPass456!',
    ], $accessC);
    expect($changed['status'])->toBe(200)
        ->and($changed['body']['data']['revoked_sessions'])->toBeGreaterThanOrEqual(1);

    expect(sendJson($kernel, 'GET', '/api/v1/auth/me', [], $accessC)['status'])->toBe(401);
    expect(sendJson($kernel, 'POST', '/api/v1/auth/refresh', [], null, ['larapix_rt' => $refreshC])['status'])->toBe(401);
    expect(sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'alice-refresh@example.com',
        'password' => 'NewSecretPass456!',
    ])['status'])->toBe(200);
});

it('supports configurable body and both refresh transport modes cleanly', function (): void {
    // 1. Body-only mode (mobile/API clients): returns refresh_token in JSON and sets NO cookie
    $bodyApp = bootAuthUserHttpApp(['refresh_token.transport' => 'body']);
    $bodyApp->container()->make(\App\Modules\User\UserService::class)->create('Mobile User', 'mobile@example.com', 'SecretPass123!');
    $bodyKernel = $bodyApp->container()->make(HttpKernel::class);

    $login = sendJson($bodyKernel, 'POST', '/api/v1/auth/login', [
        'email' => 'mobile@example.com',
        'password' => 'SecretPass123!',
    ]);
    expect($login['status'])->toBe(200)
        ->and($login['body']['data']['refresh_token'])->toBeString()
        ->and($login['body']['data']['refresh_expires_in'])->toBeGreaterThan(0)
        ->and($login['cookies'])->toBe([]);

    $refreshed = sendJson($bodyKernel, 'POST', '/api/v1/auth/refresh', [
        'refresh_token' => $login['body']['data']['refresh_token'],
    ], originHeaders: []);
    expect($refreshed['status'])->toBe(200)
        ->and($refreshed['body']['data']['refresh_token'])->not->toBe($login['body']['data']['refresh_token'])
        ->and($refreshed['cookies'])->toBe([]);

    // 2. Both mode: sets HttpOnly cookie AND returns refresh_token in JSON
    $bothApp = bootAuthUserHttpApp(['refresh_token.transport' => 'both']);
    $bothApp->container()->make(\App\Modules\User\UserService::class)->create('Hybrid User', 'hybrid@example.com', 'SecretPass123!');
    $bothKernel = $bothApp->container()->make(HttpKernel::class);

    $bothLogin = sendJson($bothKernel, 'POST', '/api/v1/auth/login', [
        'email' => 'hybrid@example.com',
        'password' => 'SecretPass123!',
    ]);
    expect($bothLogin['status'])->toBe(200)
        ->and($bothLogin['body']['data']['refresh_token'])->toBeString()
        ->and($bothLogin['cookies']['larapix_rt'] ?? null)->toBeInstanceOf(Cookie::class)
        ->and($bothLogin['cookies']['larapix_rt']->getValue())->toBe($bothLogin['body']['data']['refresh_token']);
});

it('enforces configurable OTP and Cloudflare Turnstile flows while keeping both OFF by default', function (): void {
    // 1. Default OFF: send-otp & verify-otp return 400
    $defaultApp = bootAuthUserHttpApp();
    $defaultKernel = $defaultApp->container()->make(HttpKernel::class);

    expect(sendJson($defaultKernel, 'POST', '/api/v1/auth/send-otp', [
        'email' => 'nobody@example.com',
        'password' => 'SecretPass123!',
    ])['status'])->toBe(400);

    expect(sendJson($defaultKernel, 'POST', '/api/v1/auth/verify-otp', [
        'email' => 'nobody@example.com',
        'otp' => '123456',
    ])['status'])->toBe(400);

    // 2. Both OTP and Turnstile enabled
    $app = bootAuthUserHttpApp([
        'otp.enabled' => true,
        'otp.max_attempts' => 2,
        'otp.resend_cooldown_seconds' => 60,
        'turnstile.enabled' => true,
    ]);

    $sentCodes = [];
    $app->container()->instance(OtpDeliveryInterface::class, new class ($sentCodes) implements OtpDeliveryInterface {
        /** @param array<string, string> $sentCodes */
        public function __construct(private array &$sentCodes) {}

        public function send(string $email, string $code, int $ttlSeconds, string $recipientName): void
        {
            $this->sentCodes[$email] = $code;
        }
    });

    $app->container()->instance(TurnstileVerifierInterface::class, new class implements TurnstileVerifierInterface {
        public function verify(?string $token, ?string $ipAddress = null): void
        {
            if ($token !== 'valid-turnstile-token') {
                throw TurnstileException::verificationFailed();
            }
        }
    });

    $app->container()->make(\App\Modules\User\UserService::class)->create('Otp User', 'otp@example.com', 'SecretPass123!');
    $kernel = $app->container()->make(HttpKernel::class);

    // Missing/invalid Turnstile token fails with 400 on /login, /send-otp, and /verify-otp
    expect(sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'otp@example.com',
        'password' => 'SecretPass123!',
    ])['status'])->toBe(400);

    expect(sendJson($kernel, 'POST', '/api/v1/auth/send-otp', [
        'email' => 'otp@example.com',
        'password' => 'SecretPass123!',
        'turnstile_token' => 'bad-token',
    ])['status'])->toBe(400);

    // Valid Turnstile + password on /login triggers OTP challenge (no token/cookie yet)
    $otpChallenge = sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'otp@example.com',
        'password' => 'SecretPass123!',
        'turnstile_token' => 'valid-turnstile-token',
    ]);
    expect($otpChallenge['status'])->toBe(200)
        ->and($otpChallenge['body']['data']['otp_required'])->toBeTrue()
        ->and($otpChallenge['cookies'])->toBe([])
        ->and(isset($sentCodes['otp@example.com']))->toBeTrue();

    // Resend within cooldown returns 429
    expect(sendJson($kernel, 'POST', '/api/v1/auth/send-otp', [
        'email' => 'otp@example.com',
        'password' => 'SecretPass123!',
        'turnstile_token' => 'valid-turnstile-token',
    ])['status'])->toBe(429);

    // Missing Turnstile on /verify-otp is rejected with 400
    expect(sendJson($kernel, 'POST', '/api/v1/auth/verify-otp', [
        'email' => 'otp@example.com',
        'otp' => '000000',
    ])['status'])->toBe(400);

    // Wrong OTP attempt #1 -> 401; attempt #2 (reaches max_attempts=2) -> 429 and discards OTP
    expect(sendJson($kernel, 'POST', '/api/v1/auth/verify-otp', [
        'email' => 'otp@example.com',
        'otp' => '000000',
        'turnstile_token' => 'valid-turnstile-token',
    ])['status'])->toBe(401);

    expect(sendJson($kernel, 'POST', '/api/v1/auth/verify-otp', [
        'email' => 'otp@example.com',
        'otp' => '000001',
        'turnstile_token' => 'valid-turnstile-token',
    ])['status'])->toBe(429);

    // Re-issue fresh OTP via /send-otp (previous OTP was discarded on max_attempts)
    $reissued = sendJson($kernel, 'POST', '/api/v1/auth/send-otp', [
        'email' => 'otp@example.com',
        'password' => 'SecretPass123!',
        'turnstile_token' => 'valid-turnstile-token',
    ]);
    expect($reissued['status'])->toBe(200);
    $freshCode = $sentCodes['otp@example.com'];

    // Verify valid OTP -> returns session + HttpOnly cookie; replaying same OTP fails 401 (single-use)
    $verified = sendJson($kernel, 'POST', '/api/v1/auth/verify-otp', [
        'email' => 'otp@example.com',
        'otp' => $freshCode,
        'turnstile_token' => 'valid-turnstile-token',
    ]);
    expect($verified['status'])->toBe(200)
        ->and($verified['body']['data']['access_token'])->toBeString()
        ->and($verified['body']['data']['user']['email'])->toBe('otp@example.com')
        ->and($verified['cookies']['larapix_rt'] ?? null)->toBeInstanceOf(Cookie::class);

    expect(sendJson($kernel, 'POST', '/api/v1/auth/verify-otp', [
        'email' => 'otp@example.com',
        'otp' => $freshCode,
        'turnstile_token' => 'valid-turnstile-token',
    ])['status'])->toBe(401);

    // LogOtpDelivery fails closed in production and staging (anything outside local/testing)
    $prodDelivery = new LogOtpDelivery(new NullLogger(), 'production');
    expect(static fn() => $prodDelivery->send('otp@example.com', '123456', 300, 'Otp User'))
        ->toThrow(ConfigurationException::class, 'OtpDeliveryInterface');
    $stagingDelivery = new LogOtpDelivery(new NullLogger(), 'staging');
    expect(static fn() => $stagingDelivery->send('otp@example.com', '123456', 300, 'Otp User'))
        ->toThrow(ConfigurationException::class, 'OtpDeliveryInterface');
});

it('prevents cross-request auth takeover in persistent FrankenPHP worker mode', function (): void {
    $app = bootAuthUserHttpApp();
    $userService = $app->container()->make(\App\Modules\User\UserService::class);
    $userService->create('Alice', 'alice@worker.test', 'SecretPass123!');
    $userService->create('Bob', 'bob@worker.test', 'SecretPass123!');
    $kernel = $app->container()->make(HttpKernel::class);

    $aliceToken = (string) sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'alice@worker.test',
        'password' => 'SecretPass123!',
    ])['body']['data']['access_token'];

    $bobToken = (string) sendJson($kernel, 'POST', '/api/v1/auth/login', [
        'email' => 'bob@worker.test',
        'password' => 'SecretPass123!',
    ])['body']['data']['access_token'];

    // Request 1: Authenticated as Alice
    $req1 = sendJson($kernel, 'GET', '/api/v1/auth/me', [], $aliceToken);
    expect($req1['status'])->toBe(200)
        ->and($req1['body']['data']['email'])->toBe('alice@worker.test');

    // Request 2: Same worker, NO Authorization header -> MUST be 401 (never inherit Alice!)
    $req2 = sendJson($kernel, 'GET', '/api/v1/auth/me');
    expect($req2['status'])->toBe(401);

    // Request 3: Same worker, invalid Bearer token -> MUST be 401 (never inherit Alice!)
    $req3 = sendJson($kernel, 'GET', '/api/v1/auth/me', [], 'invalid.jwt.garbage');
    expect($req3['status'])->toBe(401);

    // Request 4: Same worker, Bob's JWT -> MUST resolve strictly to Bob
    $req4 = sendJson($kernel, 'GET', '/api/v1/auth/me', [], $bobToken);
    expect($req4['status'])->toBe(200)
        ->and($req4['body']['data']['email'])->toBe('bob@worker.test');
});

it('runs DatabaseSeeder idempotently seeding only RBAC roles without hardcoded credentials', function (): void {
    $app = bootAuthUserHttpApp();

    $seeder = $app->container()->make(SeederRunner::class);
    $seeder->run(DatabaseSeeder::class);
    $seeder->run(DatabaseSeeder::class);

    $users = $app->container()->make(UserRepositoryInterface::class)->list();
    $roles = $app->container()->make(RbacRepositoryInterface::class)->listRoles();
    $slugs = array_map(static fn(\App\Modules\Auth\Rbac\RoleDefinition $r): string => $r->slug, $roles);

    expect($users)->toBe([])
        ->and($slugs)->toContain('admin', 'user');
});

it('fails fast during boot when Auth is enabled without a UserCredentialsProviderInterface binding', function (): void {
    $root = dirname(__DIR__, 2);
    /** @var list<class-string<\Larapix\Core\Contracts\ServiceProviderInterface>> $providers */
    $providers = require $root . '/bootstrap/providers.php';

    $app = (new Application($root))
        ->withoutEnvLoading()
        ->withProviders($providers)
        ->withModules([$root . '/app/Modules/Auth/module.php']);

    expect(static fn() => $app->boot(RuntimeMode::Http))
        ->toThrow(\Larapix\Core\Application\LifecycleException::class, 'UserCredentialsProviderInterface');
});

it('fails closed when JWT_SECRET is missing or shorter than 32 characters', function (): void {
    $service = new LcobucciJwtTokenService(secret: 'too-short');

    expect(static fn() => $service->issue(new AuthIdentity(1, 'a@b.c', 'A')))
        ->toThrow(ConfigurationException::class, 'at least 32 characters');
});

it('requires a trusted origin before changing a cookie session', function (string $sameSite): void {
    $app = bootAuthUserHttpApp(['refresh_token.cookie.secure' => true, 'refresh_token.cookie.same_site' => $sameSite]);
    $app->config()->set('app.url', 'https://api.example.test');
    $app->config()->set('http.cors.allowed_origins', 'https://spa.example.test');
    $app->config()->set('http.cors.supports_credentials', true);
    provisionTestAdmin($app);
    $kernel = $app->container()->make(HttpKernel::class);
    $login = sendJson($kernel, 'POST', '/api/v1/auth/login', ['email' => 'admin@larapix.test', 'password' => 'AdminSecret123!'], originHeaders: ['HTTP_ORIGIN' => 'https://api.example.test']);
    $cookie = $login['cookies']['larapix_rt'];
    expect($cookie->isSecure())->toBeTrue()->and($cookie->isHttpOnly())->toBeTrue()->and($cookie->getSameSite())->toBe($sameSite);
    $jar = ['larapix_rt' => $cookie->getValue()];
    foreach (['refresh', 'logout'] as $action) {
        foreach ([[], ['HTTP_ORIGIN' => 'null'], ['HTTP_ORIGIN' => 'https://unknown.example.test', 'HTTP_REFERER' => 'https://api.example.test/']] as $headers) {
            $denied = sendJson($kernel, 'POST', '/api/v1/auth/' . $action, cookies: $jar, originHeaders: $headers);
            expect($denied['status'])->toBe(403)->and($denied['cookies'])->toBe([]);
        }
    }
    $rotated = sendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: $jar, originHeaders: ['HTTP_ORIGIN' => 'https://spa.example.test']);
    expect($rotated['status'])->toBe(200)
        ->and($rotated['response']->headers->get('Access-Control-Allow-Credentials'))->toBe('true')
        ->and($rotated['response']->headers->get('Access-Control-Allow-Origin'))->toBe('https://spa.example.test');
    $jar = ['larapix_rt' => $rotated['cookies']['larapix_rt']->getValue()];
    $logout = sendJson($kernel, 'POST', '/api/v1/auth/logout', cookies: $jar, originHeaders: ['HTTP_REFERER' => 'https://api.example.test/account']);
    expect($logout['body']['data']['revoked'])->toBeTrue();
})->with(['lax', 'none']);

it('normalizes Origin and CORS allowlist casing while still rejecting malformed origins and wildcards', function (): void {
    $app = bootAuthUserHttpApp(['refresh_token.cookie.secure' => true, 'refresh_token.cookie.same_site' => 'Lax']);
    $app->config()->set('app.url', 'https://api.example.test');
    $app->config()->set('http.cors.allowed_origins', 'https://SPA.Example.Test');
    $app->config()->set('http.cors.supports_credentials', true);
    provisionTestAdmin($app);
    $kernel = $app->container()->make(HttpKernel::class);

    $login = sendJson($kernel, 'POST', '/api/v1/auth/login', ['email' => 'admin@larapix.test', 'password' => 'AdminSecret123!'], originHeaders: ['HTTP_ORIGIN' => 'https://api.example.test']);
    $jar = ['larapix_rt' => $login['cookies']['larapix_rt']->getValue()];

    // Malformed Origin with trailing slash must still fail closed
    $trailingSlash = sendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: $jar, originHeaders: ['HTTP_ORIGIN' => 'https://api.example.test/']);
    expect($trailingSlash['status'])->toBe(403);

    // Uppercase Origin matching APP_URL succeeds
    $upperApi = sendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: $jar, originHeaders: ['HTTP_ORIGIN' => 'HTTPS://API.EXAMPLE.TEST']);
    expect($upperApi['status'])->toBe(200);
    $jar = ['larapix_rt' => $upperApi['cookies']['larapix_rt']->getValue()];

    // Lowercase Origin matching mixed-case CORS_ALLOWED_ORIGINS succeeds
    $mixedCors = sendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: $jar, originHeaders: ['HTTP_ORIGIN' => 'https://spa.example.test']);
    expect($mixedCors['status'])->toBe(200);
    $jar = ['larapix_rt' => $mixedCors['cookies']['larapix_rt']->getValue()];

    // Wildcard in CORS_ALLOWED_ORIGINS never grants cross-origin cookie authority
    $app->config()->set('http.cors.allowed_origins', '*');
    $wildcardDenied = sendJson($kernel, 'POST', '/api/v1/auth/refresh', cookies: $jar, originHeaders: ['HTTP_ORIGIN' => 'https://spa.example.test']);
    expect($wildcardDenied['status'])->toBe(403);
});

it('requires Secure for cross-site cookies and forces Secure in production', function (): void {
    expect(fn() => new App\Modules\Auth\RefreshTokens\RefreshCookieFactory(secure: false, sameSite: 'None'))
        ->toThrow(ConfigurationException::class, 'SameSite=None');
    $previous = $_ENV;
    try {
        $_ENV['APP_ENV'] = 'production';
        $_ENV['AUTH_REFRESH_COOKIE_SECURE'] = 'false';
        $config = require dirname(__DIR__, 2) . '/config/auth.php';
        expect($config['refresh_token']['cookie']['secure'])->toBeTrue();
    } finally {
        $_ENV = $previous;
    }
});
