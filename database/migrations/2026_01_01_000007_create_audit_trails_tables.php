<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Larapix\Core\Application\Env;
use Larapix\Core\Database\Migration;
use Larapix\Core\Database\SchemaResolver;

return new class extends Migration {
    public function getConnection(): ?string
    {
        $configured = $this->configString('audit.connection') ?? Env::nullableString('AUDIT_DB_CONNECTION');

        if ($configured === null || trim($configured) === '') {
            return null;
        }

        return trim($configured);
    }

    public function up(): void
    {
        $schema = $this->resolveSchemaName();
        $outboxTable = $this->qualifyAuditTable($schema, $this->configString('audit.outbox_table') ?? Env::string('AUDIT_OUTBOX_TABLE', 'audit_outbox'));
        $trailsTable = $this->qualifyAuditTable($schema, $this->configString('audit.trails_table') ?? Env::string('AUDIT_TRAILS_TABLE', 'audit_trails'));

        if ($schema !== null && strtolower($this->db()->getDriverName()) === 'pgsql') {
            SchemaResolver::validateIdentifier($schema);
            $this->db()->statement(sprintf('CREATE SCHEMA IF NOT EXISTS "%s"', $schema));
        }

        $this->schema()->create($outboxTable, static function (Blueprint $table): void {
            $table->id();
            $table->string('event_id', 36)->unique();
            $table->string('module', 64)->index();
            $table->string('entity_type', 255)->index();
            $table->string('entity_id', 64)->index();
            $table->string('event', 24)->index();
            $table->text('payload');
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(5);
            $table->timestamp('available_at')->index();
            $table->timestamp('locked_at')->nullable()->index();
            $table->string('locked_by', 64)->nullable();
            $table->timestamp('processed_at')->nullable()->index();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['status', 'available_at'], 'idx_audit_outbox_status_available');
        });

        $this->schema()->create($trailsTable, static function (Blueprint $table): void {
            $table->id();
            $table->string('event_id', 36)->unique();
            $table->string('module', 64)->index();
            $table->string('entity_type', 255)->index();
            $table->string('entity_id', 64)->index();
            $table->string('event', 24)->index();
            $table->text('old_values')->nullable();
            $table->text('new_values')->nullable();
            $table->string('actor_type', 32)->default('system');
            $table->string('actor_id', 64)->nullable()->index();
            $table->string('request_id', 64)->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('occurred_at')->index();
            $table->timestamp('created_at')->index();

            $table->index(['module', 'entity_type', 'entity_id'], 'idx_audit_trails_entity');
        });
    }

    public function down(): void
    {
        $schema = $this->resolveSchemaName();
        $outboxTable = $this->qualifyAuditTable($schema, $this->configString('audit.outbox_table') ?? Env::string('AUDIT_OUTBOX_TABLE', 'audit_outbox'));
        $trailsTable = $this->qualifyAuditTable($schema, $this->configString('audit.trails_table') ?? Env::string('AUDIT_TRAILS_TABLE', 'audit_trails'));

        $this->schema()->dropIfExists($trailsTable);
        $this->schema()->dropIfExists($outboxTable);
    }

    private function resolveSchemaName(): ?string
    {
        $configured = $this->configString('audit.schema') ?? Env::nullableString('AUDIT_DB_SCHEMA');

        if ($configured === null || trim($configured) === '') {
            return null;
        }

        return trim($configured);
    }

    private function qualifyAuditTable(?string $schema, string $table): string
    {
        $trimmed = trim($table);
        SchemaResolver::validateIdentifier($trimmed);

        if ($schema !== null && strtolower($this->db()->getDriverName()) === 'pgsql') {
            SchemaResolver::validateIdentifier($schema);

            return $schema . '.' . $trimmed;
        }

        return $trimmed;
    }
};
