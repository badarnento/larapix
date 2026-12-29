<?php

declare(strict_types=1);

use App\Modules\AuditTrails\AuditTrailsServiceProvider;

return [
    'name' => 'audit_trails',
    'version' => '1.0.0',
    'enabled' => true,
    'allow_audit_trail' => false,
    'dependencies' => [
        'core',
        'database',
        'auth',
    ],
    'providers' => [
        AuditTrailsServiceProvider::class,
    ],
    'routes' => __DIR__ . '/routes.php',
];
