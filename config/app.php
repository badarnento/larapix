<?php

declare(strict_types=1);

use Larapix\Core\Application\Env;

return [
    'name' => Env::string('APP_NAME', 'Larapix'),
    'env' => Env::string('APP_ENV', 'production'),
    'debug' => Env::bool('APP_DEBUG', false),
    'url' => Env::string('APP_URL', 'http://127.0.0.1:8400'),
    'timezone' => Env::string('APP_TIMEZONE', 'UTC'),
    'key' => Env::nullableString('APP_KEY'),
];
