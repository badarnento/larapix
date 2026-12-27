<?php

declare(strict_types=1);

use Larapi\Core\Application\Env;

return [
    'name' => Env::string('APP_NAME', 'Larapi'),
    'env' => Env::string('APP_ENV', 'production'),
    'debug' => Env::bool('APP_DEBUG', false),
    'url' => Env::string('APP_URL', 'http://127.0.0.1:8000'),
    'timezone' => Env::string('APP_TIMEZONE', 'UTC'),
    'key' => Env::nullableString('APP_KEY'),
];
