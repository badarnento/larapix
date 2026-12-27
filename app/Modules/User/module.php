<?php

declare(strict_types=1);

use App\Modules\User\UserServiceProvider;

return [
    'name' => 'user',
    'version' => '1.0.0',
    'enabled' => true,
    'dependencies' => [
        'core',
        'database',
        'auth',
    ],
    'providers' => [
        UserServiceProvider::class,
    ],
    'routes' => __DIR__ . '/routes.php',
];
