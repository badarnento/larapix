<?php

declare(strict_types=1);

namespace Larapi\Core\Database;

/**
 * Qualifies an Eloquent model's table with its logical schema on schema-capable
 * drivers (`pgsql`, `sqlsrv`) while remaining unqualified on `sqlite` / `mysql`.
 */
trait UsesSchema
{
    abstract protected function databaseSchema(): string;

    public function getTable(): string
    {
        $baseTable = parent::getTable();

        if (str_contains($baseTable, '.') || static::getConnectionResolver() === null) {
            return $baseTable;
        }

        return SchemaResolver::qualifyFromConfig($this->getConnection(), $this->databaseSchema(), $baseTable);
    }
}
