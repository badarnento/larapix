<?php

declare(strict_types=1);

use App\Modules\Codebook\CodebookServiceProvider;
use Larapix\Core\Application\Env;

return [
    'name' => 'codebook',
    'version' => '1.0.0',
    'enabled' => Env::bool('MODULE_CODEBOOK_ENABLED', false),
    'allow_audit_trail' => true,
    'audit_events' => [
        'created',
        'updated',
        'deleted',
    ],
    'audit_exclude' => [],
    'dependencies' => ['core', 'database', 'cache', 'auth'],
    'providers' => [
        CodebookServiceProvider::class,
    ],
    'routes' => __DIR__ . '/routes.php',
    'migrations' => __DIR__ . '/database/migrations',
];
