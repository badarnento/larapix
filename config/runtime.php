<?php

declare(strict_types=1);

use Larapi\Core\Application\Env;

return [
    'http' => [
        'driver' => Env::string('HTTP_RUNTIME', 'builtin'),
        'host' => Env::string('HTTP_HOST', '127.0.0.1'),
        'port' => Env::int('HTTP_PORT', 8000),
    ],

    'frankenphp' => [
        'mode' => Env::string('FRANKENPHP_MODE', 'classic'),
        'worker_count' => Env::int('FRANKENPHP_WORKERS', 4),
        'max_requests' => Env::int('FRANKENPHP_MAX_REQUESTS', 1000),
    ],
];
