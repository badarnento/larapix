<?php

declare(strict_types=1);

use Larapix\Core\Application\Env;

$isStrictEnv = ! Env::isDevelopmentEnvironment(Env::string('APP_ENV', 'production'));

return [
    'cors' => [
        'enabled' => true,
        'allowed_origins' => Env::string('CORS_ALLOWED_ORIGINS', $isStrictEnv ? '' : '*'),
        'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        'allowed_headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'X-Request-Id', 'X-API-Key'],
        'exposed_headers' => ['X-Request-Id'],
        'max_age' => 600,
        'supports_credentials' => Env::bool('CORS_SUPPORTS_CREDENTIALS', false),
    ],

    'trusted_proxies' => [
        'proxies' => Env::string('TRUSTED_PROXIES', ''),
        'headers' => Env::nullableString('TRUSTED_PROXY_HEADERS'),
    ],

    'pagination' => [
        'max_offset' => max(100, Env::int('PAGINATION_MAX_OFFSET', 100000)),
        'max_per_page' => max(1, Env::int('PAGINATION_MAX_PER_PAGE', 100)),
    ],

    'security_headers' => [
        'enabled' => true,
        'headers' => [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'geolocation=(), microphone=(), camera=()',
        ],
    ],

    'api_key' => [
        'header' => Env::string('API_KEY_HEADER', 'X-API-Key'),
        'keys' => Env::string('API_KEYS', ''),
    ],

    'rate_limit' => [
        'store' => Env::string('RATE_LIMIT_STORE', 'cache'),
        'max_attempts' => Env::int('RATE_LIMIT_MAX_ATTEMPTS', 60),
        'decay_seconds' => Env::int('RATE_LIMIT_DECAY_SECONDS', 60),
    ],

    'health' => [
        'check_database' => Env::bool('HEALTH_CHECK_DB', false),
    ],
];
