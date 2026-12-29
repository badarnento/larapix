<?php

declare(strict_types=1);

use App\Modules\User\UserServiceProvider;

return [
    'name' => 'user',
    'version' => '1.0.0',
    'enabled' => true,
    'allow_audit_trail' => false,
    'audit_events' => [
        'created',
        'updated',
        'deleted',
        'restored',
    ],
    'audit_exclude' => [
        'password',
        'password_hash',
        'remember_token',
        'two_factor_secret',
    ],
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
