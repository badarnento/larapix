<?php

declare(strict_types=1);

namespace Larapix\Core\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration as IlluminateMigration;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use RuntimeException;

/**
 * Clean Larapix migration base class providing `$this->schema()`, `$this->db()`,
 * and driver-aware per-schema helpers (`$this->table()`, `$this->ensureSchema()`)
 * without static Facades.
 */
abstract class Migration extends IlluminateMigration
{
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
