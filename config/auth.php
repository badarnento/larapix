<?php

declare(strict_types=1);

use Larapix\Core\Application\Env;

$appEnv = Env::normalizeEnvironment(Env::string('APP_ENV', 'production'));
$isStrictEnv = ! Env::isDevelopmentEnvironment($appEnv);
$cookieSecure = $isStrictEnv || Env::bool('AUTH_REFRESH_COOKIE_SECURE', false);

return [
    'default_guard' => Env::string('AUTH_GUARD', 'jwt'),

    'bcrypt_rounds' => Env::int('BCRYPT_ROUNDS', 12),

    'jwt' => [
        'secret' => Env::nullableString('JWT_SECRET'),
        'algorithm' => Env::string('JWT_ALGORITHM', 'HS256'),
        'ttl' => Env::int('JWT_TTL', 900),
        'issuer' => Env::string('JWT_ISSUER', Env::string('APP_URL', 'http://127.0.0.1:8400')),
        'audience' => Env::nullableString('JWT_AUDIENCE'),
        'leeway' => Env::int('JWT_LEEWAY', 0),
        'stateful_access_token' => Env::bool('AUTH_STATEFUL_ACCESS_TOKEN', true),
    ],

    'refresh_token' => [
        'ttl' => Env::int('REFRESH_TOKEN_TTL', 1209600), // 14 days inactivity expiry
        'max_lifetime' => Env::int('AUTH_REFRESH_MAX_LIFETIME', 2592000), // 30 days absolute session expiry
        'transport' => strtolower(Env::string('AUTH_REFRESH_TRANSPORT', 'cookie')), // cookie | body | both
        'max_sessions' => max(1, Env::int('AUTH_MAX_SESSIONS', 2)),
        'reuse_grace_seconds' => max(0, Env::int('AUTH_REFRESH_REUSE_GRACE_SECONDS', 30)),
        'cookie' => [
            'name' => Env::string('AUTH_REFRESH_COOKIE_NAME', 'larapix_rt'),
            'path' => Env::string('AUTH_REFRESH_COOKIE_PATH', '/api/v1/auth'),
            'domain' => Env::nullableString('AUTH_REFRESH_COOKIE_DOMAIN'),
            'secure' => $cookieSecure,
            'same_site' => Env::string('AUTH_REFRESH_COOKIE_SAMESITE', 'Lax'),
        ],
    ],

    'otp' => [
        'enabled' => Env::bool('AUTH_OTP_ENABLED', false),
        'ttl_seconds' => max(60, Env::int('AUTH_OTP_TTL_SECONDS', 300)),
        'resend_cooldown_seconds' => max(10, Env::int('AUTH_OTP_RESEND_COOLDOWN_SECONDS', 60)),
        'max_attempts' => max(1, Env::int('AUTH_OTP_MAX_ATTEMPTS', 5)),
    ],

    'turnstile' => [
        'enabled' => Env::bool('AUTH_TURNSTILE_ENABLED', false),
        'secret' => Env::nullableString('AUTH_TURNSTILE_SECRET'),
        'verify_url' => Env::string('AUTH_TURNSTILE_VERIFY_URL', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'),
        'timeout_seconds' => max(1, Env::int('AUTH_TURNSTILE_TIMEOUT_SECONDS', 5)),
    ],

    'rbac' => [
        'fresh_lookup' => Env::bool('AUTH_RBAC_FRESH_LOOKUP', false),
        'default_role' => Env::string('AUTH_DEFAULT_ROLE', 'user'),
    ],
];
