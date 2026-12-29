<?php

declare(strict_types=1);

namespace Larapix\Core\Database;

use Illuminate\Database\Connection;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Contracts\ConfigInterface;

/**
 * Driver-aware database schema resolver.
 *
 * Qualifies tables with their logical schema (e.g. `credentials.users`, `master.items`, `system.migrations`)
 * on schema-capable drivers (`pgsql`, `sqlsrv`), and transparently falls back to unqualified table names
 * on drivers without native in-database schemas (`sqlite`, `mysql`, `mariadb`).
 */
final class SchemaResolver
{
    public const SYSTEM = 'system';

    public const CREDENTIALS = 'credentials';

    public const MASTER = 'master';

    private const IDENTIFIER_PATTERN = '/^[a-zA-Z_][a-zA-Z0-9_]*$/';

    /** @var list<string> */
    private const DEFAULT_DRIVERS = ['pgsql', 'sqlsrv'];

    public function __construct(
        private readonly ConfigInterface $config,
    ) {}

    public function isEnabled(): bool
    {
        return $this->config->bool('database.schemas.enabled', true);
    }

    /**
     * @return list<string>
     */
    public function supportedDrivers(): array
    {
        $configured = $this->config->array('database.schemas.drivers', self::DEFAULT_DRIVERS);
        $drivers = [];

        foreach ($configured as $driver) {
            if (is_string($driver) && $driver !== '') {
                $drivers[] = strtolower($driver);
            }
        }

        return $drivers !== [] ? array_values(array_unique($drivers)) : self::DEFAULT_DRIVERS;
    }

    public function isEnabledForDriver(string $driver): bool
    {
        return $this->isEnabled() && in_array(strtolower($driver), $this->supportedDrivers(), true);
    }

    public function supportsSchemas(?string $connection = null): bool
    {
        $connName = $connection ?? $this->config->string('database.default', 'pgsql');
        $driver = $this->config->string('database.connections.' . $connName . '.driver', '');

        return $this->isEnabledForDriver($driver);
    }

    /**
     * @return array<string, string>
     */
    public function definitions(): array
    {
        $raw = $this->config->array('database.schemas.definitions', [
            self::SYSTEM => self::SYSTEM,
            self::CREDENTIALS => self::CREDENTIALS,
            self::MASTER => self::MASTER,
        ]);

        $definitions = [];

        foreach ($raw as $logical => $physical) {
            if (! is_string($logical) || ! is_string($physical) || trim($physical) === '') {
                continue;
            }

            $definitions[$logical] = self::validateIdentifier($physical);
        }

        return $definitions;
    }

    public function schemaName(string $logicalSchema): string
    {
        $definitions = $this->definitions();
        $resolved = $definitions[$logicalSchema] ?? $logicalSchema;

        return self::validateIdentifier($resolved);
    }

    /**
     * @return list<string>
     */
    public function allSchemas(): array
    {
        return array_values(array_unique(array_values($this->definitions())));
    }

    public function searchPath(): string
    {
        $schemas = $this->allSchemas();

        if (! in_array('public', $schemas, true)) {
            $schemas[] = 'public';
        }

        return implode(',', $schemas);
    }

    /**
     * Qualifies a table name with its logical schema when the target connection supports schemas.
     */
    public function table(string $logicalSchema, string $table, ?string $connection = null): string
    {
        if (str_contains($table, '.')) {
            return $table;
        }

        if (! $this->supportsSchemas($connection)) {
            return $table;
        }

        return $this->schemaName($logicalSchema) . '.' . $table;
    }

    public function ensureSchema(Connection $connection, string $logicalSchema): void
    {
        $driver = strtolower($connection->getDriverName());

        if (! $this->isEnabledForDriver($driver)) {
            return;
        }

        self::executeCreateSchema($connection, $driver, $this->schemaName($logicalSchema));
    }

    public function ensureAllSchemas(Connection $connection): void
    {
        foreach (array_keys($this->definitions()) as $logical) {
            $this->ensureSchema($connection, $logical);
        }
    }

    public static function qualifyFromConfig(Connection $connection, string $logicalSchema, string $table): string
    {
        if (str_contains($table, '.')) {
            return $table;
        }

        $meta = $connection->getConfig('_larapix_schemas');

        if (! is_array($meta) || ($meta['enabled'] ?? false) !== true) {
            return $table;
        }

        $definitions = is_array($meta['definitions'] ?? null) ? $meta['definitions'] : [];
        $schema = is_string($definitions[$logicalSchema] ?? null) ? $definitions[$logicalSchema] : $logicalSchema;

        return self::validateIdentifier($schema) . '.' . $table;
    }

    public static function ensureSchemaFromConfig(Connection $connection, string $logicalSchema): void
    {
        $meta = $connection->getConfig('_larapix_schemas');

        if (! is_array($meta) || ($meta['enabled'] ?? false) !== true) {
            return;
        }

        $definitions = is_array($meta['definitions'] ?? null) ? $meta['definitions'] : [];
        $schema = is_string($definitions[$logicalSchema] ?? null) ? $definitions[$logicalSchema] : $logicalSchema;

        self::executeCreateSchema($connection, strtolower($connection->getDriverName()), self::validateIdentifier($schema));
    }

    public static function ensureAllSchemasFromConfig(Connection $connection): void
    {
        $meta = $connection->getConfig('_larapix_schemas');

        if (! is_array($meta) || ($meta['enabled'] ?? false) !== true) {
            return;
        }

        $definitions = is_array($meta['definitions'] ?? null) ? $meta['definitions'] : [];
        $driver = strtolower($connection->getDriverName());

        foreach ($definitions as $schema) {
            if (is_string($schema) && $schema !== '') {
                self::executeCreateSchema($connection, $driver, self::validateIdentifier($schema));
            }
        }
    }

    public static function dropSchemaFromConfig(Connection $connection, string $logicalSchema): void
    {
        $meta = $connection->getConfig('_larapix_schemas');

        if (! is_array($meta) || ($meta['enabled'] ?? false) !== true) {
            return;
        }

        $definitions = is_array($meta['definitions'] ?? null) ? $meta['definitions'] : [];
        $schema = is_string($definitions[$logicalSchema] ?? null) ? $definitions[$logicalSchema] : $logicalSchema;
        $name = self::validateIdentifier($schema);
        $driver = strtolower($connection->getDriverName());

        if ($driver === 'pgsql') {
            $connection->statement(sprintf('DROP SCHEMA IF EXISTS "%s" RESTRICT', $name));
        } elseif ($driver === 'sqlsrv') {
            $connection->statement(sprintf(
                "IF EXISTS (SELECT 1 FROM sys.schemas WHERE name = N'%s') AND NOT EXISTS (SELECT 1 FROM sys.objects WHERE schema_id = SCHEMA_ID(N'%s')) EXEC(N'DROP SCHEMA [%s]')",
                $name,
                $name,
                $name,
            ));
        }
    }

    private static function executeCreateSchema(Connection $connection, string $driver, string $name): void
    {
        if ($driver === 'pgsql') {
            $connection->statement(sprintf('CREATE SCHEMA IF NOT EXISTS "%s"', $name));
        } elseif ($driver === 'sqlsrv') {
            $connection->statement(sprintf(
                "IF NOT EXISTS (SELECT 1 FROM sys.schemas WHERE name = N'%s') EXEC(N'CREATE SCHEMA [%s]')",
                $name,
                $name,
            ));
        }
    }

    public static function validateIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier);

        if (preg_match(self::IDENTIFIER_PATTERN, $trimmed) !== 1) {
            throw new ConfigurationException(sprintf(
                'Invalid database schema identifier "%s". Only ASCII letters, digits, and underscores are allowed.',
                $identifier,
            ));
        }

        return $trimmed;
    }
}
