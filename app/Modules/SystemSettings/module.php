<?php

declare(strict_types=1);

use App\Modules\SystemSettings\SystemSettingsServiceProvider;
use Larapix\Core\Application\Env;

return [
    'name' => 'system_settings',
    'version' => '1.0.0',
    'enabled' => Env::bool('MODULE_SYSTEM_SETTINGS_ENABLED', false),
    'allow_audit_trail' => true,
    'audit_events' => [
        'created',
        'updated',
        'deleted',
    ],
    'audit_exclude' => [
        'encrypted_value',
    ],
    'dependencies' => ['core', 'database', 'cache', 'auth'],
    'providers' => [
        SystemSettingsServiceProvider::class,
    ],
    'routes' => __DIR__ . '/routes.php',
    'migrations' => __DIR__ . '/database/migrations',
];
