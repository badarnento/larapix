<?php

declare(strict_types=1);

use Larapix\Core\Database\DatabaseServiceProvider;
use Larapix\Core\Services\CacheServiceProvider;
use Larapix\Core\Services\LoggingServiceProvider;
use Larapix\Core\Services\SecurityServiceProvider;

return [
    LoggingServiceProvider::class,
    DatabaseServiceProvider::class,
    CacheServiceProvider::class,
    SecurityServiceProvider::class,
];
