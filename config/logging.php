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
        'current_password',
        'new_password',
        'token',
        'access_token',
        'refresh_token',
        'authorization',
        'api_key',
        'x-api-key',
        'secret',
        'app_key',
    ],
];
