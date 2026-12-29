<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails;

use Illuminate\Database\Connection;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Database\SchemaResolver;

/**
 * Resolves configurable `audit_outbox` and `audit_trails` table names with optional
 * PostgreSQL schema qualification (requiring no separate schema or database by default).
 */
final readonly class AuditTableResolver
{
    private ?string $schema;

    private string $outboxTable;

    private string $trailsTable;

    public function __construct(ConfigInterface $config)
    {
        $rawSchema = $config->get('audit.schema');
        $this->schema = is_string($rawSchema) && trim($rawSchema) !== '' ? trim($rawSchema) : null;

        if ($this->schema !== null) {
            SchemaResolver::validateIdentifier($this->schema);
        }

        $outbox = trim($config->string('audit.outbox_table', 'audit_outbox'));
        $trails = trim($config->string('audit.trails_table', 'audit_trails'));

        SchemaResolver::validateIdentifier($outbox);
        SchemaResolver::validateIdentifier($trails);

        $this->outboxTable = $outbox;
        $this->trailsTable = $trails;
    }

    public function outboxTable(Connection $connection): string
    {
        return $this->qualify($connection, $this->outboxTable);
    }

    public function trailsTable(Connection $connection): string
    {
        return $this->qualify($connection, $this->trailsTable);
    }

    public function isOwnTable(string $tableName): bool
    {
        $clean = strtolower(trim($tableName));
        $dotPos = strrpos($clean, '.');
        $unqualified = $dotPos !== false ? substr($clean, $dotPos + 1) : $clean;

        return $unqualified === strtolower($this->outboxTable)
            || $unqualified === strtolower($this->trailsTable);
    }

    private function qualify(Connection $connection, string $table): string
    {
        if ($this->schema !== null && strtolower($connection->getDriverName()) === 'pgsql') {
            return $this->schema . '.' . $table;
        }

        return $table;
    }
}
