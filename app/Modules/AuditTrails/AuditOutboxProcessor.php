<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Larapix\Core\Application\Uuid;
use Larapix\Core\Database\DatabaseManager;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Transactional Outbox processor that reliably delivers pending `audit_outbox`
 * events into append-only `audit_trails` with per-claim lease fencing tokens,
 * crash recovery, exponential backoff retries, SKIP LOCKED worker concurrency,
 * and strict `event_id` idempotency.
 */
final class AuditOutboxProcessor
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly AuditTableResolver $tables,
        private readonly AuditAttributeSanitizer $sanitizer,
        private readonly LoggerInterface $logger,
        private readonly int $defaultBatchSize = 100,
        private readonly int $retryBackoffSeconds = 30,
        private readonly int $lockTimeoutSeconds = 120,
        private readonly ?string $connectionName = null,
    ) {}

    /**
     * Releases any stale `processing` leases left behind by crashed workers,
     * claims up to `$batchSize` due events atomically with unique fencing tokens,
     * and delivers them idempotently.
     *
     * @return array{recovered: int, claimed: int, processed: int, retried: int, failed: int, skipped: int}
     */
    public function processBatch(
        ?int $batchSize = null,
        ?string $workerId = null,
        ?int $nowTimestamp = null,
        ?string $connectionName = null,
    ): array {
        $this->database->boot();
        $now = $nowTimestamp ?? time();
        $limit = max(1, $batchSize ?? $this->defaultBatchSize);
        $connName = $connectionName ?? $this->connectionName;
        $workerPrefix = $workerId !== null && trim($workerId) !== ''
            ? mb_substr(trim($workerId), 0, 27)
            : 'worker';

        $recovered = $this->recoverStaleLeases($now, $connName);
        $claimedRows = $this->claimBatch($limit, $workerPrefix, $now, $connName);

        $processed = 0;
        $retried = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($claimedRows as $row) {
            $leaseToken = (string) $row->locked_by;
            $outcome = $this->deliverRow($row, $leaseToken, $now, $connName);

            if ($outcome === 'processed') {
                $processed++;
            } elseif ($outcome === 'retried') {
                $retried++;
            } elseif ($outcome === 'failed') {
                $failed++;
            } else {
                $skipped++;
            }
        }

        return [
            'recovered' => $recovered,
            'claimed' => count($claimedRows),
            'processed' => $processed,
            'retried' => $retried,
            'failed' => $failed,
            'skipped' => $skipped,
        ];
    }

    /**
     * Reclaims rows stuck in `processing` past `lockTimeoutSeconds` after a worker crash,
     * re-checking `locked_at <= cutoff` and `locked_by` atomically inside the UPDATE (CAS).
     */
    public function recoverStaleLeases(?int $nowTimestamp = null, ?string $connectionName = null): int
    {
        $this->database->boot();
        $now = $nowTimestamp ?? time();
        $staleCutoff = gmdate('Y-m-d H:i:s', $now - max(10, $this->lockTimeoutSeconds));
        $nowSql = gmdate('Y-m-d H:i:s', $now);
        $connName = $connectionName ?? $this->connectionName;

        return $this->database->transaction(function (Connection $connection) use ($staleCutoff, $nowSql): int {
            $outboxTable = $this->tables->outboxTable($connection);

            $staleRows = $connection->table($outboxTable)
                ->where('status', 'processing')
                ->whereNotNull('locked_at')
                ->where('locked_at', '<=', $staleCutoff)
                ->get(['id', 'attempts', 'max_attempts', 'locked_by']);

            $recovered = 0;

            foreach ($staleRows as $row) {
                $id = (int) $row->id;
                $attempts = (int) $row->attempts;
                $maxAttempts = max(1, (int) $row->max_attempts);
                $lockedBy = is_string($row->locked_by) ? $row->locked_by : null;

                $updateQuery = $connection->table($outboxTable)
                    ->where('id', $id)
                    ->where('status', 'processing')
                    ->whereNotNull('locked_at')
                    ->where('locked_at', '<=', $staleCutoff);

                if ($lockedBy !== null) {
                    $updateQuery->where('locked_by', $lockedBy);
                } else {
                    $updateQuery->whereNull('locked_by');
                }

                if ($attempts >= $maxAttempts) {
                    $affected = $updateQuery->update([
                        'status' => 'failed',
                        'locked_at' => null,
                        'locked_by' => null,
                        'last_error' => 'Worker lease expired after reaching maximum delivery attempts.',
                        'updated_at' => $nowSql,
                    ]);
                } else {
                    $affected = $updateQuery->update([
                        'status' => 'pending',
                        'locked_at' => null,
                        'locked_by' => null,
                        'available_at' => $nowSql,
                        'last_error' => 'Recovered after worker lease timeout.',
                        'updated_at' => $nowSql,
                    ]);
                }

                $recovered += $affected;
            }

            return $recovered;
        }, $connName);
    }

    /**
     * @return list<stdClass>
     */
    private function claimBatch(int $limit, string $workerPrefix, int $now, ?string $connectionName): array
    {
        $nowSql = gmdate('Y-m-d H:i:s', $now);

        return $this->database->transaction(function (Connection $connection) use ($limit, $workerPrefix, $nowSql): array {
            $outboxTable = $this->tables->outboxTable($connection);
            $driver = strtolower($connection->getDriverName());

            $query = $connection->table($outboxTable)
                ->where('status', 'pending')
                ->where('available_at', '<=', $nowSql)
                ->orderBy('id', 'asc')
                ->limit($limit);

            if (in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
                $query->lock('for update skip locked');
            }

            /** @var list<stdClass> $candidates */
            $candidates = $query->get()->all();

            if ($candidates === []) {
                return [];
            }

            $claimed = [];

            foreach ($candidates as $row) {
                $id = (int) $row->id;
                $nextAttempts = ((int) $row->attempts) + 1;
                // Unique per-claim fencing token (max 27 + 1 + 36 = 64 chars)
                $leaseToken = $workerPrefix . ':' . Uuid::generate();

                $updated = $connection->table($outboxTable)
                    ->where('id', $id)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'processing',
                        'attempts' => $nextAttempts,
                        'locked_at' => $nowSql,
                        'locked_by' => $leaseToken,
                        'updated_at' => $nowSql,
                    ]);

                if ($updated === 1) {
                    $row->attempts = $nextAttempts;
                    $row->status = 'processing';
                    $row->locked_at = $nowSql;
                    $row->locked_by = $leaseToken;
                    $claimed[] = $row;
                }
            }

            return $claimed;
        }, $connectionName);
    }

    /**
     * Delivers a claimed row strictly while this worker still holds `$leaseToken`.
     * Exposed internally as `deliverClaimedRow()` for deterministic lease-loss regression tests.
     */
    public function deliverClaimedRow(stdClass $row, string $leaseToken, ?int $nowTimestamp = null, ?string $connectionName = null): string
    {
        return $this->deliverRow($row, $leaseToken, $nowTimestamp ?? time(), $connectionName ?? $this->connectionName);
    }

    private function deliverRow(stdClass $row, string $leaseToken, int $now, ?string $connectionName): string
    {
        $id = (int) $row->id;
        $attempts = (int) $row->attempts;
        $maxAttempts = max(1, (int) $row->max_attempts);
        $nowSql = gmdate('Y-m-d H:i:s', $now);

        try {
            $decoded = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($decoded)) {
                throw new RuntimeException('Audit outbox payload must decode to a JSON object.');
            }

            $oldValues = is_array($decoded['old_values'] ?? null) ? $decoded['old_values'] : [];
            $newValues = is_array($decoded['new_values'] ?? null) ? $decoded['new_values'] : [];
            $actorType = is_string($decoded['actor_type'] ?? null) && $decoded['actor_type'] !== ''
                ? $decoded['actor_type']
                : 'system';
            $actorId = is_scalar($decoded['actor_id'] ?? null) ? (string) $decoded['actor_id'] : null;
            $requestId = is_string($decoded['request_id'] ?? null) ? $this->sanitizer->sanitizeText($decoded['request_id'], 64) : null;
            $ipAddress = is_string($decoded['ip_address'] ?? null) ? $this->sanitizer->sanitizeText($decoded['ip_address'], 45) : null;
            $userAgent = is_string($decoded['user_agent'] ?? null) ? $this->sanitizer->sanitizeText($decoded['user_agent'], 512) : null;
            $occurredAt = is_string($decoded['occurred_at'] ?? null) && $decoded['occurred_at'] !== ''
                ? $decoded['occurred_at']
                : $nowSql;

            $oldJson = json_encode($oldValues, JSON_THROW_ON_ERROR);
            $newJson = json_encode($newValues, JSON_THROW_ON_ERROR);

            $delivered = $this->database->transaction(function (Connection $connection) use (
                $id,
                $row,
                $leaseToken,
                $nowSql,
                $oldJson,
                $newJson,
                $actorType,
                $actorId,
                $requestId,
                $ipAddress,
                $userAgent,
                $occurredAt,
            ): bool {
                $trailsTable = $this->tables->trailsTable($connection);
                $outboxTable = $this->tables->outboxTable($connection);
                $driver = strtolower($connection->getDriverName());

                // 1. Lock & verify lease ownership BEFORE inserting into audit_trails (fencing check)
                $leaseQuery = $connection->table($outboxTable)
                    ->where('id', $id)
                    ->where('status', 'processing')
                    ->where('locked_by', $leaseToken);

                if (in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
                    $leaseQuery->lockForUpdate();
                }

                if ($leaseQuery->first(['id']) === null) {
                    return false;
                }

                // 2. Normal INSERT (never INSERT IGNORE): use a savepoint so PostgreSQL does not abort
                //    the outer transaction on an idempotent duplicate `event_id`, while any non-duplicate
                //    SQL error rethrows and triggers retry/dead-letter handling.
                $eventId = (string) $row->event_id;

                try {
                    $connection->transaction(static function () use (
                        $connection,
                        $trailsTable,
                        $eventId,
                        $row,
                        $oldJson,
                        $newJson,
                        $actorType,
                        $actorId,
                        $requestId,
                        $ipAddress,
                        $userAgent,
                        $occurredAt,
                        $nowSql,
                    ): void {
                        $connection->table($trailsTable)->insert([
                            'event_id' => $eventId,
                            'module' => (string) $row->module,
                            'entity_type' => (string) $row->entity_type,
                            'entity_id' => (string) $row->entity_id,
                            'event' => (string) $row->event,
                            'old_values' => $oldJson,
                            'new_values' => $newJson,
                            'actor_type' => $actorType,
                            'actor_id' => $actorId,
                            'request_id' => $requestId,
                            'ip_address' => $ipAddress,
                            'user_agent' => $userAgent,
                            'occurred_at' => $occurredAt,
                            'created_at' => $nowSql,
                        ]);
                    });
                } catch (QueryException $exception) {
                    if (
                        ! $this->isDuplicateEventError($exception)
                        || ! $this->trailExists($connection, $trailsTable, $eventId)
                    ) {
                        throw $exception;
                    }
                }

                // 3. Atomically finalize outbox row guarded by exact fencing token
                $updated = $connection->table($outboxTable)
                    ->where('id', $id)
                    ->where('status', 'processing')
                    ->where('locked_by', $leaseToken)
                    ->update([
                        'status' => 'processed',
                        'processed_at' => $nowSql,
                        'locked_at' => null,
                        'locked_by' => null,
                        'last_error' => null,
                        'updated_at' => $nowSql,
                    ]);

                return $updated === 1;
            }, $connectionName);

            return $delivered ? 'processed' : 'skipped';
        } catch (Throwable $exception) {
            $safeError = $this->sanitizer->sanitizeErrorMessage($exception->getMessage());
            $exhausted = $attempts >= $maxAttempts;
            $backoffSeconds = max(1, $this->retryBackoffSeconds) * (2 ** min(8, max(0, $attempts - 1)));
            $nextAvailable = gmdate('Y-m-d H:i:s', $now + $backoffSeconds);

            $conn = $this->database->connection($connectionName);
            $affected = $conn
                ->table($this->tables->outboxTable($conn))
                ->where('id', $id)
                ->where('status', 'processing')
                ->where('locked_by', $leaseToken)
                ->update([
                    'status' => $exhausted ? 'failed' : 'pending',
                    'available_at' => $exhausted ? $nowSql : $nextAvailable,
                    'locked_at' => null,
                    'locked_by' => null,
                    'last_error' => $safeError,
                    'updated_at' => $nowSql,
                ]);

            if ($affected !== 1) {
                $this->logger->warning('Audit outbox worker lost lease before recording failure; skipping status update.', [
                    'outbox_id' => $id,
                    'event_id' => (string) $row->event_id,
                    'lease_token' => $leaseToken,
                ]);

                return 'skipped';
            }

            $this->logger->error('Audit outbox event delivery failed.', [
                'outbox_id' => $id,
                'event_id' => (string) $row->event_id,
                'module' => (string) $row->module,
                'attempts' => $attempts,
                'max_attempts' => $maxAttempts,
                'status' => $exhausted ? 'failed' : 'pending',
                'error' => $safeError,
            ]);

            return $exhausted ? 'failed' : 'retried';
        }
    }

    private function trailExists(Connection $connection, string $trailsTable, string $eventId): bool
    {
        return $connection->table($trailsTable)->where('event_id', $eventId)->exists();
    }

    private function isDuplicateEventError(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $message = strtolower($exception->getMessage());

        return $sqlState === '23505'
            || ($sqlState === '23000' && (str_contains($message, 'unique') || str_contains($message, 'duplicate')));
    }
}
