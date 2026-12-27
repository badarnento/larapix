<?php

declare(strict_types=1);

use Larapi\Core\Database\DatabaseServiceProvider;
use Larapi\Core\Services\CacheServiceProvider;
use Larapi\Core\Services\LoggingServiceProvider;
use Larapi\Core\Services\SecurityServiceProvider;

return [
    LoggingServiceProvider::class,
    DatabaseServiceProvider::class,
    CacheServiceProvider::class,
    SecurityServiceProvider::class,
];
