<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails;

use InvalidArgumentException;
use Larapix\Core\Database\DatabaseManager;
use stdClass;

/**
 * Append-only read/query repository for `audit_trails`, plus operational
 * inspection, retry, and retention pruning for `audit_outbox` and `audit_trails`.
 */
final class AuditTrailRepository
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly AuditTableResolver $tables,
        private readonly ?string $connectionName = null,
    ) {}

    /**
     * @param  array{
     *     module?: string,
     *     entity_type?: string,
     *     entity_id?: string,
     *     event?: string,
     *     actor_id?: string,
     *     request_id?: string,
     *     from?: string,
     *     to?: string
     * }  $filters
     * @return array{items: list<AuditTrailRecord>, total: int}
     */
    public function paginate(array $filters = [], int $limit = 20, int $offset = 0, ?string $connectionName = null): array
    {
        $this->database->boot();
        $connection = $this->database->connection($connectionName ?? $this->connectionName);
        $table = $this->tables->trailsTable($connection);

        $query = $connection->table($table);

        foreach (['module', 'entity_type', 'entity_id', 'event', 'actor_id', 'request_id'] as $column) {
            $value = $filters[$column] ?? null;

            if (is_string($value) && trim($value) !== '') {
                $query->where($column, trim($value));
            }
        }

        if (is_string($filters['from'] ?? null) && trim($filters['from']) !== '') {
            $query->where('occurred_at', '>=', trim($filters['from']));
        }

        if (is_string($filters['to'] ?? null) && trim($filters['to']) !== '') {
            $query->where('occurred_at', '<=', trim($filters['to']));
        }

        $total = (clone $query)->count();

        $rows = $query
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(max(1, min(100, $limit)))
            ->offset(max(0, $offset))
            ->get();

        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->toTrailRecord($row);
        }

        return [
            'items' => $items,
            'total' => $total,
        ];
    }

    public function findById(int $id, ?string $connectionName = null): ?AuditTrailRecord
    {
        $this->database->boot();
        $connection = $this->database->connection($connectionName ?? $this->connectionName);
        $row = $connection->table($this->tables->trailsTable($connection))
            ->where('id', $id)
            ->first();

        return $row instanceof stdClass ? $this->toTrailRecord($row) : null;
    }

    /**
     * @return list<AuditOutboxRecord>
     */
    public function listFailedOutbox(int $limit = 50, ?string $connectionName = null): array
    {
        $this->database->boot();
        $connection = $this->database->connection($connectionName ?? $this->connectionName);
        $rows = $connection->table($this->tables->outboxTable($connection))
            ->where('status', 'failed')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(max(1, min(500, $limit)))
            ->get();

        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->toOutboxRecord($row);
        }

        return $items;
    }

    public function retryFailedOutbox(?int $id = null, ?string $connectionName = null): int
    {
        $this->database->boot();
        $connection = $this->database->connection($connectionName ?? $this->connectionName);
        $nowSql = gmdate('Y-m-d H:i:s');

        $query = $connection->table($this->tables->outboxTable($connection))
            ->where('status', 'failed');

        if ($id !== null) {
            $query->where('id', $id);
        }

        return $query->update([
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $nowSql,
            'locked_at' => null,
            'locked_by' => null,
            'last_error' => null,
            'updated_at' => $nowSql,
        ]);
    }

    /**
     * Deletes audit trail history older than `$retentionDays` and completed (`processed`)
     * outbox rows older than `$outboxRetentionDays`. Pending, processing, and failed
     * outbox rows are never deleted automatically.
     *
     * @return array{trails: int, outbox: int}
     */
    public function prune(
        int $retentionDays,
        int $outboxRetentionDays,
        ?int $nowTimestamp = null,
        ?string $connectionName = null,
    ): array {
        if ($retentionDays < 1) {
            throw new InvalidArgumentException('Audit trail retention days must be a positive integer (>= 1).');
        }

        if ($outboxRetentionDays < 1) {
            throw new InvalidArgumentException('Audit outbox retention days must be a positive integer (>= 1).');
        }

        $this->database->boot();
        $now = $nowTimestamp ?? time();
        $connection = $this->database->connection($connectionName ?? $this->connectionName);

        $trailsCutoff = gmdate('Y-m-d H:i:s', $now - ($retentionDays * 86400));
        $outboxCutoff = gmdate('Y-m-d H:i:s', $now - ($outboxRetentionDays * 86400));

        $prunedTrails = $connection->table($this->tables->trailsTable($connection))
            ->where('occurred_at', '<=', $trailsCutoff)
            ->delete();

        $prunedOutbox = $connection->table($this->tables->outboxTable($connection))
            ->where('status', 'processed')
            ->whereNotNull('processed_at')
            ->where('processed_at', '<=', $outboxCutoff)
            ->delete();

        return [
            'trails' => $prunedTrails,
            'outbox' => $prunedOutbox,
        ];
    }

    private function toTrailRecord(stdClass $row): AuditTrailRecord
    {
        return new AuditTrailRecord(
            id: (int) ($row->id ?? 0),
            eventId: (string) ($row->event_id ?? ''),
            module: (string) ($row->module ?? ''),
            entityType: (string) ($row->entity_type ?? ''),
            entityId: (string) ($row->entity_id ?? ''),
            event: (string) ($row->event ?? ''),
            oldValues: $this->decodeJsonMap($row->old_values ?? null),
            newValues: $this->decodeJsonMap($row->new_values ?? null),
            actorType: (string) ($row->actor_type ?? 'system'),
            actorId: is_scalar($row->actor_id ?? null) ? (string) $row->actor_id : null,
            requestId: is_string($row->request_id ?? null) ? $row->request_id : null,
            ipAddress: is_string($row->ip_address ?? null) ? $row->ip_address : null,
            userAgent: is_string($row->user_agent ?? null) ? $row->user_agent : null,
            occurredAt: (string) ($row->occurred_at ?? ''),
            createdAt: (string) ($row->created_at ?? ''),
        );
    }

    private function toOutboxRecord(stdClass $row): AuditOutboxRecord
    {
        return new AuditOutboxRecord(
            id: (int) ($row->id ?? 0),
            eventId: (string) ($row->event_id ?? ''),
            module: (string) ($row->module ?? ''),
            entityType: (string) ($row->entity_type ?? ''),
            entityId: (string) ($row->entity_id ?? ''),
            event: (string) ($row->event ?? ''),
            status: (string) ($row->status ?? ''),
            attempts: (int) ($row->attempts ?? 0),
            maxAttempts: (int) ($row->max_attempts ?? 0),
            availableAt: (string) ($row->available_at ?? ''),
            lockedAt: is_string($row->locked_at ?? null) ? $row->locked_at : null,
            lockedBy: is_string($row->locked_by ?? null) ? $row->locked_by : null,
            processedAt: is_string($row->processed_at ?? null) ? $row->processed_at : null,
            lastError: is_string($row->last_error ?? null) ? $row->last_error : null,
            createdAt: (string) ($row->created_at ?? ''),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonMap(mixed $raw): array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $result */
        $result = [];

        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }
}
