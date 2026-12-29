<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails;

use Illuminate\Database\Connection;
use Larapix\Core\Application\Uuid;

/**
 * Writes audit events into `audit_outbox` on the exact database connection
 * executing the business mutation so both commit or roll back atomically.
 */
final readonly class AuditOutboxWriter
{
    public function __construct(
        private AuditTableResolver $tables,
        private AuditAttributeSanitizer $sanitizer,
        private int $maxAttempts = 5,
    ) {}

    /**
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     */
    public function enqueue(
        Connection $connection,
        string $module,
        string $entityType,
        string $entityId,
        string $event,
        array $oldValues,
        array $newValues,
        string $actorType,
        ?string $actorId,
        ?string $requestId,
        ?string $ipAddress,
        ?string $userAgent,
        ?int $occurredAtTimestamp = null,
    ): string {
        $now = $occurredAtTimestamp ?? time();
        $nowSql = gmdate('Y-m-d H:i:s', $now);
        $eventId = Uuid::generate();

        $payload = json_encode([
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'request_id' => $this->sanitizer->sanitizeText($requestId, 64),
            'ip_address' => $this->sanitizer->sanitizeText($ipAddress, 45),
            'user_agent' => $this->sanitizer->sanitizeText($userAgent, 512),
            'occurred_at' => $nowSql,
        ], JSON_THROW_ON_ERROR);

        $connection->table($this->tables->outboxTable($connection))->insert([
            'event_id' => $eventId,
            'module' => $module,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'event' => $event,
            'payload' => $payload,
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => max(1, $this->maxAttempts),
            'available_at' => $nowSql,
            'locked_at' => null,
            'locked_by' => null,
            'processed_at' => null,
            'last_error' => null,
            'created_at' => $nowSql,
            'updated_at' => $nowSql,
        ]);

        return $eventId;
    }
}
