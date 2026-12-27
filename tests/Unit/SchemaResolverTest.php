<?php

declare(strict_types=1);

use Larapix\Core\Application\ConfigRepository;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Database\SchemaResolver;

it('qualifies tables per logical schema on pgsql and sqlsrv and falls back cleanly on sqlite and mysql', function (): void {
    $config = new ConfigRepository([
        'database' => [
            'default' => 'pgsql',
            'schemas' => [
                'enabled' => true,
                'drivers' => ['pgsql', 'sqlsrv'],
                'definitions' => [
                    'system' => 'system',
                    'credentials' => 'credentials',
                    'master' => 'master',
                ],
            ],
            'connections' => [
                'pgsql' => ['driver' => 'pgsql'],
                'sqlsrv' => ['driver' => 'sqlsrv'],
                'sqlite' => ['driver' => 'sqlite'],
                'mysql' => ['driver' => 'mysql'],
            ],
        ],
    ]);

    $resolver = new SchemaResolver($config);

    // PostgreSQL (default)
    expect($resolver->supportsSchemas())->toBeTrue()
        ->and($resolver->table(SchemaResolver::CREDENTIALS, 'users'))->toBe('credentials.users')
        ->and($resolver->table(SchemaResolver::MASTER, 'products'))->toBe('master.products')
        ->and($resolver->table(SchemaResolver::SYSTEM, 'migrations'))->toBe('system.migrations')
        ->and($resolver->searchPath())->toBe('system,credentials,master,public');

    // SQL Server
    expect($resolver->supportsSchemas('sqlsrv'))->toBeTrue()
        ->and($resolver->table(SchemaResolver::CREDENTIALS, 'roles', 'sqlsrv'))->toBe('credentials.roles');

    // SQLite & MySQL fall back to unqualified table names
    expect($resolver->supportsSchemas('sqlite'))->toBeFalse()
        ->and($resolver->table(SchemaResolver::CREDENTIALS, 'users', 'sqlite'))->toBe('users')
        ->and($resolver->table(SchemaResolver::SYSTEM, 'migrations', 'sqlite'))->toBe('migrations')
        ->and($resolver->supportsSchemas('mysql'))->toBeFalse()
        ->and($resolver->table(SchemaResolver::MASTER, 'products', 'mysql'))->toBe('products');

    // Already-qualified table names are preserved verbatim
    expect($resolver->table(SchemaResolver::CREDENTIALS, 'custom.users'))->toBe('custom.users');
});

it('disables schema qualification when DB_SCHEMAS_ENABLED is false and rejects invalid schema names', function (): void {
    $disabled = new SchemaResolver(new ConfigRepository([
        'database' => [
            'default' => 'pgsql',
            'schemas' => [
                'enabled' => false,
                'drivers' => ['pgsql'],
                'definitions' => ['credentials' => 'credentials'],
            ],
            'connections' => [
                'pgsql' => ['driver' => 'pgsql'],
            ],
        ],
    ]));

    expect($disabled->supportsSchemas())->toBeFalse()
        ->and($disabled->table(SchemaResolver::CREDENTIALS, 'users'))->toBe('users');

    $invalid = new SchemaResolver(new ConfigRepository([
        'database' => [
            'default' => 'pgsql',
            'schemas' => [
                'enabled' => true,
                'drivers' => ['pgsql'],
                'definitions' => ['credentials' => 'bad; DROP TABLE users; --'],
            ],
            'connections' => [
                'pgsql' => ['driver' => 'pgsql'],
            ],
        ],
    ]));

    expect(static fn() => $invalid->table(SchemaResolver::CREDENTIALS, 'users'))
        ->toThrow(ConfigurationException::class, 'Invalid database schema identifier');
});

it('ships PostgreSQL as the default database connection in config/database.php', function (): void {
    $previous = getenv('DB_CONNECTION');
    putenv('DB_CONNECTION');
    unset($_ENV['DB_CONNECTION'], $_SERVER['DB_CONNECTION']);

    try {
        /** @var array<string, mixed> $dbConfig */
        $dbConfig = require dirname(__DIR__, 2) . '/config/database.php';

        expect($dbConfig['default'])->toBe('pgsql')
            ->and($dbConfig['schemas']['definitions'])->toMatchArray([
                'system' => 'system',
                'credentials' => 'credentials',
                'master' => 'master',
            ]);
    } finally {
        if ($previous !== false) {
            putenv('DB_CONNECTION=' . $previous);
            $_ENV['DB_CONNECTION'] = $previous;
            $_SERVER['DB_CONNECTION'] = $previous;
        }
    }
});
