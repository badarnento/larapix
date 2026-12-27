<?php

declare(strict_types=1);

use App\Modules\Auth\AuthServiceProvider;

return [
    'name' => 'auth',
    'version' => '1.0.0',
    'enabled' => true,
    'dependencies' => [
        'core',
        'database',
    ],
    'providers' => [
        AuthServiceProvider::class,
    ],
    'routes' => __DIR__ . '/routes.php',
];
