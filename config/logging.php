<?php

declare(strict_types=1);

use Larapix\Core\Application\Env;

return [
    'default' => Env::string('LOG_CHANNEL', 'stack'),

    'channels' => [
        'stack' => [
            'driver' => 'stack',
            'channels' => ['daily', 'stderr'],
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => 'larapix.log',
            'level' => Env::string('LOG_LEVEL', 'debug'),
            'days' => Env::int('LOG_DAILY_DAYS', 14),
        ],

        'stderr' => [
            'driver' => 'stderr',
            'level' => Env::string('LOG_LEVEL', 'debug'),
        ],

        'silent' => [
            'driver' => 'null',
        ],

        'null' => [
            'driver' => 'null',
        ],
    ],

    'redacted_keys' => [
        'password',
        'password_confirmation',
        'password_hash',
        'current_password',
        'new_password',
        'token',
        'access_token',
        'access_token_hash',
        'refresh_token',
        'token_hash',
        'previous_token_hash',
        'turnstile_token',
        'otp',
        'otp_code',
        'otp_hash',
        'authorization',
        'cookie',
        'set-cookie',
        'api_key',
        'x-api-key',
        'secret',
        'jwt_secret',
        'app_key',
        'db_password',
        'redis_password',
    ],
];
