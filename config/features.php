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
    ],
    'redis' => [
        'enabled' => Env::bool('FEATURE_REDIS', false),
        'host' => Env::string('REDIS_HOST', '127.0.0.1'),
        'port' => Env::int('REDIS_PORT', 6379),
        'password' => Env::nullableString('REDIS_PASSWORD'),
        'database' => Env::int('REDIS_DB', 0),
    ],
];
