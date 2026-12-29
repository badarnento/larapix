<?php

declare(strict_types=1);

namespace Larapix\Core\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration as IlluminateMigration;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Larapix\Core\Contracts\ConfigInterface;
use RuntimeException;

/**
 * Clean Larapix migration base class providing `$this->schema()`, `$this->db()`,
 * scoped config lookups, and driver-aware per-schema helpers (`$this->table()`,
 * `$this->ensureSchema()`) without static Facades.
 */
abstract class Migration extends IlluminateMigration
{
    private static ?ConfigInterface $activeConfig = null;

    /**
     * Scopes configuration for the duration of a migration run, always restoring
     * previous state in `finally` so no state leaks across tests or runs.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function withConfig(?ConfigInterface $config, Closure $callback): mixed
    {
        $previous = self::$activeConfig;
        self::$activeConfig = $config;

        try {
            return $callback();
        } finally {
            self::$activeConfig = $previous;
        }
    }

    protected function configString(string $key): ?string
    {
        if (self::$activeConfig === null) {
            return null;
        }

        $value = self::$activeConfig->get($key);

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    protected function db(): Connection
    {
        $connection = Model::getConnectionResolver()?->connection($this->getConnection());

        if (! $connection instanceof Connection) {
            throw new RuntimeException('Database connection resolver is not initialized.');
        }

        return $connection;
    }

    protected function schema(): SchemaBuilder
    {
        return $this->db()->getSchemaBuilder();
    }

    protected function table(string $logicalSchema, string $table): string
    {
        return SchemaResolver::qualifyFromConfig($this->db(), $logicalSchema, $table);
    }

    protected function ensureSchema(string $logicalSchema): void
    {
        SchemaResolver::ensureSchemaFromConfig($this->db(), $logicalSchema);
    }

    protected function ensureAllSchemas(): void
    {
        SchemaResolver::ensureAllSchemasFromConfig($this->db());
    }

    protected function dropSchemaIfExists(string $logicalSchema): void
    {
        SchemaResolver::dropSchemaFromConfig($this->db(), $logicalSchema);
    }
}
