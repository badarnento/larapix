<?php

declare(strict_types=1);

use Larapix\Core\Application\Env;

return [
    'scheduler' => [
        'enabled' => Env::bool('FEATURE_SCHEDULER', false),
    ],
    'filesystem' => [
        'enabled' => Env::bool('FEATURE_FILESYSTEM', false),
        'driver' => Env::string('FILESYSTEM_DRIVER', 'local'),
        'root' => Env::nullableString('FILESYSTEM_ROOT'),
    ],
    'queue' => [
        'enabled' => Env::bool('FEATURE_QUEUE', false),
        'driver' => Env::string('QUEUE_DRIVER', 'sync'),
        'max_attempts' => Env::int('QUEUE_MAX_ATTEMPTS', 3),
        'retry_backoff_seconds' => Env::int('QUEUE_RETRY_BACKOFF_SECONDS', 30),
        'lock_timeout_seconds' => Env::int('QUEUE_LOCK_TIMEOUT_SECONDS', 120),
    ],
    'redis' => [
        'enabled' => Env::bool('FEATURE_REDIS', false),
        'host' => Env::string('REDIS_HOST', '127.0.0.1'),
        'port' => Env::int('REDIS_PORT', 6379),
        'password' => Env::nullableString('REDIS_PASSWORD'),
        'database' => Env::int('REDIS_DB', 0),
    ],
];
