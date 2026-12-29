<?php

declare(strict_types=1);

use Larapix\Core\Application\Env;
use Larapix\Core\Database\SchemaResolver;

$systemSchema = Env::string('DB_SCHEMA_SYSTEM', SchemaResolver::SYSTEM);
$credentialsSchema = Env::string('DB_SCHEMA_CREDENTIALS', SchemaResolver::CREDENTIALS);
$masterSchema = Env::string('DB_SCHEMA_MASTER', SchemaResolver::MASTER);
$defaultSearchPath = implode(',', array_unique([$credentialsSchema, $masterSchema, $systemSchema, 'public']));

return [
    'default' => Env::string('DB_CONNECTION', 'pgsql'),

    'migrations' => 'migrations',

    /*
    |--------------------------------------------------------------------------
    | Driver-Aware Logical Schemas
    |--------------------------------------------------------------------------
    |
    | On drivers supporting native in-database schemas (PostgreSQL, SQL Server),
    | tables are organized per logical schema (e.g. `credentials.users`,
    | `master.*`, `system.codebook_sets`, `system.system_settings`). On SQLite
    | and MySQL/MariaDB, SchemaResolver falls back transparently to unqualified
    | portable table names.
    |
    */
    'schemas' => [
        'enabled' => Env::bool('DB_SCHEMAS_ENABLED', true),
        'drivers' => ['pgsql', 'sqlsrv'],
        'definitions' => [
            SchemaResolver::SYSTEM => $systemSchema,
            SchemaResolver::CREDENTIALS => $credentialsSchema,
            SchemaResolver::MASTER => $masterSchema,
        ],
    ],

    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'host' => Env::string('DB_HOST', '127.0.0.1'),
            'port' => Env::int('DB_PORT', 5432),
            'database' => Env::string('DB_DATABASE', 'larapix'),
            'username' => Env::string('DB_USERNAME', 'larapix'),
            'password' => Env::string('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => Env::string('DB_SEARCH_PATH', Env::string('DB_SCHEMA', $defaultSearchPath)),
            'sslmode' => Env::string('DB_SSLMODE', 'prefer'),
        ],

        'sqlite' => [
            'driver' => 'sqlite',
            'database' => Env::string('DB_DATABASE', 'database/database.sqlite'),
            'prefix' => '',
            'foreign_key_constraints' => Env::bool('DB_FOREIGN_KEYS', true),
        ],

        'mysql' => [
            'driver' => 'mysql',
            'host' => Env::string('DB_HOST', '127.0.0.1'),
            'port' => Env::int('DB_PORT', 3306),
            'database' => Env::string('DB_DATABASE', 'larapix'),
            'username' => Env::string('DB_USERNAME', 'root'),
            'password' => Env::string('DB_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'host' => Env::string('DB_HOST', '127.0.0.1'),
            'port' => Env::int('DB_PORT', 1433),
            'database' => Env::string('DB_DATABASE', 'larapix'),
            'username' => Env::string('DB_USERNAME', 'sa'),
            'password' => Env::string('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
        ],
    ],
];
