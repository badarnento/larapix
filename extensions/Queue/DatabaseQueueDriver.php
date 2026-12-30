<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

use Illuminate\Database\Connection;
use Larapix\Core\Application\Uuid;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Database\SchemaResolver;
use stdClass;
use Throwable;

/**
 * Durable database-backed queue driver (`system.queue_jobs` + `system.queue_failed_jobs`).
 *
 * Uses `FOR UPDATE SKIP LOCKED` on PostgreSQL/MySQL/MariaDB, per-claim fencing tokens,
 * stale lease recovery, exponential backoff retries, and dead-letter persistence.
 */
final class DatabaseQueueDriver implements PersistentQueueDriverInterface
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly ContainerInterface $container,
        private readonly QueueJobSerializer $serializer = new QueueJobSerializer(),
        private readonly int $maxAttempts = 3,
        private readonly int $retryBackoffSeconds = 30,
        private readonly int $lockTimeoutSeconds = 120,
    ) {}

    public function dispatch(JobInterface $job, string $queue = 'default'): void
    {
        $this->database->boot();
        $payloadJson = $this->serializer->encode($job);
        $nowSql = gmdate('Y-m-d H:i:s');
        $conn = $this->database->connection();

        $conn->table($this->jobsTable($conn))->insert([
            'queue' => $this->normalizeQueue($queue),
            'job_class' => mb_substr($job::class, 0, 255),
            'payload' => $payloadJson,
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => max(1, $this->maxAttempts),
            'available_at' => $nowSql,
            'locked_at' => null,
            'locked_by' => null,
            'last_error' => null,
            'created_at' => $nowSql,
            'updated_at' => $nowSql,
        ]);
    }

    public function pop(string $queue = 'default'): ?JobInterface
    {
        $claimed = $this->claim($queue);

        if ($claimed === null) {
            return null;
        }

        if ($claimed->deserializationError !== null) {
            $this->fail($claimed, $claimed->deserializationError);

            return null;
        }

        $this->ack($claimed);

        return $claimed->job;
    }

    public function size(string $queue = 'default'): int
    {
        $this->database->boot();
        $conn = $this->database->connection();

        return $conn->table($this->jobsTable($conn))
            ->where('queue', $this->normalizeQueue($queue))
            ->where('status', 'pending')
            ->count();
    }

    public function claim(string $queue = 'default', ?string $workerId = null, ?int $nowTimestamp = null): ?ClaimedJob
    {
        $this->database->boot();
        $now = $nowTimestamp ?? time();
        $normalizedQueue = $this->normalizeQueue($queue);
        $workerPrefix = $workerId !== null && trim($workerId) !== ''
            ? mb_substr(trim($workerId), 0, 27)
            : 'qworker';

        $this->recoverStaleLeases($normalizedQueue, $now);

        $nowSql = gmdate('Y-m-d H:i:s', $now);

        /** @var stdClass|null $row */
        $row = $this->database->transaction(function (Connection $conn) use ($normalizedQueue, $workerPrefix, $nowSql): ?stdClass {
            $table = $this->jobsTable($conn);
            $driver = strtolower($conn->getDriverName());

            $query = $conn->table($table)
                ->where('queue', $normalizedQueue)
                ->where('status', 'pending')
                ->where('available_at', '<=', $nowSql)
                ->orderBy('id', 'asc')
                ->limit(1);

            if (in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
                $query->lock('for update skip locked');
            }

            $candidate = $query->first();

            if (! $candidate instanceof stdClass) {
                return null;
            }

            $id = (int) $candidate->id;
            $nextAttempts = ((int) $candidate->attempts) + 1;
            $leaseToken = $workerPrefix . ':' . Uuid::generate();

            $updated = $conn->table($table)
                ->where('id', $id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'processing',
                    'attempts' => $nextAttempts,
                    'locked_at' => $nowSql,
                    'locked_by' => $leaseToken,
                    'updated_at' => $nowSql,
                ]);

            if ($updated !== 1) {
                return null;
            }

            $candidate->attempts = $nextAttempts;
            $candidate->locked_by = $leaseToken;

            return $candidate;
        });

        if ($row === null) {
            return null;
        }

        $payloadJson = (string) $row->payload;
        $job = null;
        $deserializationError = null;
        $jobClass = (string) $row->job_class;

        try {
            $decoded = $this->serializer->decode($payloadJson, $this->container);
            $jobClass = $decoded['job_class'];
            $job = $decoded['job'];
        } catch (Throwable $exception) {
            $deserializationError = $exception;
        }

        return new ClaimedJob(
            id: (string) $row->id,
            queue: $normalizedQueue,
            jobClass: $jobClass,
            payloadJson: $payloadJson,
            attempts: (int) $row->attempts,
            maxAttempts: max(1, (int) $row->max_attempts),
            leaseToken: (string) $row->locked_by,
            job: $job,
            deserializationError: $deserializationError,
        );
    }

    public function ack(ClaimedJob $claimed): void
    {
        $this->database->boot();
        $conn = $this->database->connection();

        $query = $conn->table($this->jobsTable($conn))
            ->where('id', (int) $claimed->id)
            ->where('status', 'processing');

        if ($claimed->leaseToken !== null) {
            $query->where('locked_by', $claimed->leaseToken);
        }

        $query->delete();
    }

    public function fail(ClaimedJob $claimed, Throwable $exception, ?int $nowTimestamp = null): string
    {
        $this->database->boot();
        $now = $nowTimestamp ?? time();
        $nowSql = gmdate('Y-m-d H:i:s', $now);
        $safeError = $this->serializer->sanitizeError($exception->getMessage());
        $exhausted = $claimed->attempts >= $claimed->maxAttempts;

        return $this->database->transaction(function (Connection $conn) use ($claimed, $now, $nowSql, $safeError, $exhausted): string {
            $jobsTable = $this->jobsTable($conn);
            $failedTable = $this->failedTable($conn);

            $guardQuery = $conn->table($jobsTable)
                ->where('id', (int) $claimed->id)
                ->where('status', 'processing');

            if ($claimed->leaseToken !== null) {
                $guardQuery->where('locked_by', $claimed->leaseToken);
            }

            if (! $exhausted) {
                $backoff = max(1, $this->retryBackoffSeconds) * (2 ** min(8, max(0, $claimed->attempts - 1)));
                $affected = $guardQuery->update([
                    'status' => 'pending',
                    'available_at' => gmdate('Y-m-d H:i:s', $now + $backoff),
                    'locked_at' => null,
                    'locked_by' => null,
                    'last_error' => $safeError,
                    'updated_at' => $nowSql,
                ]);

                return $affected === 1 ? 'retried' : 'skipped';
            }

            $deleted = $guardQuery->delete();

            if ($deleted !== 1) {
                return 'skipped';
            }

            $conn->table($failedTable)->insert([
                'queue' => $claimed->queue,
                'job_class' => mb_substr($claimed->jobClass, 0, 255),
                'payload' => $claimed->payloadJson,
                'error' => $safeError,
                'failed_at' => $nowSql,
            ]);

            return 'failed';
        });
    }

    public function listFailed(?string $queue = null, int $limit = 50): array
    {
        $this->database->boot();
        $conn = $this->database->connection();

        $query = $conn->table($this->failedTable($conn))
            ->orderBy('id', 'desc')
            ->limit(max(1, min(500, $limit)));

        if ($queue !== null && trim($queue) !== '') {
            $query->where('queue', $this->normalizeQueue($queue));
        }

        $rows = $query->get()->all();
        $result = [];

        foreach ($rows as $row) {
            $result[] = [
                'id' => (string) $row->id,
                'queue' => (string) $row->queue,
                'job_class' => (string) $row->job_class,
                'error' => (string) $row->error,
                'failed_at' => (string) $row->failed_at,
            ];
        }

        return $result;
    }

    public function retryFailed(?string $id = null, ?string $queue = null): int
    {
        $this->database->boot();
        $nowSql = gmdate('Y-m-d H:i:s');

        return $this->database->transaction(function (Connection $conn) use ($id, $queue, $nowSql): int {
            $jobsTable = $this->jobsTable($conn);
            $failedTable = $this->failedTable($conn);

            $query = $conn->table($failedTable)->orderBy('id', 'asc');

            if ($id !== null && trim($id) !== '') {
                if (! ctype_digit(trim($id))) {
                    return 0;
                }
                $query->where('id', (int) trim($id));
            } elseif ($queue !== null && trim($queue) !== '') {
                $query->where('queue', $this->normalizeQueue($queue));
            }

            $rows = $query->get()->all();
            $retried = 0;

            foreach ($rows as $row) {
                $deleted = $conn->table($failedTable)->where('id', (int) $row->id)->delete();

                if ($deleted !== 1) {
                    continue;
                }

                $conn->table($jobsTable)->insert([
                    'queue' => (string) $row->queue,
                    'job_class' => (string) $row->job_class,
                    'payload' => (string) $row->payload,
                    'status' => 'pending',
                    'attempts' => 0,
                    'max_attempts' => max(1, $this->maxAttempts),
                    'available_at' => $nowSql,
                    'locked_at' => null,
                    'locked_by' => null,
                    'last_error' => null,
                    'created_at' => $nowSql,
                    'updated_at' => $nowSql,
                ]);
                $retried++;
            }

            return $retried;
        });
    }

    private function recoverStaleLeases(string $queue, int $now): void
    {
        $cutoffSql = gmdate('Y-m-d H:i:s', $now - max(10, $this->lockTimeoutSeconds));
        $nowSql = gmdate('Y-m-d H:i:s', $now);

        $this->database->transaction(function (Connection $conn) use ($queue, $cutoffSql, $nowSql): void {
            $jobsTable = $this->jobsTable($conn);
            $failedTable = $this->failedTable($conn);

            $stale = $conn->table($jobsTable)
                ->where('queue', $queue)
                ->where('status', 'processing')
                ->whereNotNull('locked_at')
                ->where('locked_at', '<=', $cutoffSql)
                ->get(['id', 'queue', 'job_class', 'payload', 'attempts', 'max_attempts', 'locked_by'])
                ->all();

            foreach ($stale as $row) {
                $guard = $conn->table($jobsTable)
                    ->where('id', (int) $row->id)
                    ->where('status', 'processing')
                    ->whereNotNull('locked_at')
                    ->where('locked_at', '<=', $cutoffSql);

                if (is_string($row->locked_by)) {
                    $guard->where('locked_by', $row->locked_by);
                } else {
                    $guard->whereNull('locked_by');
                }

                if ((int) $row->attempts >= max(1, (int) $row->max_attempts)) {
                    if ($guard->delete() === 1) {
                        $conn->table($failedTable)->insert([
                            'queue' => (string) $row->queue,
                            'job_class' => (string) $row->job_class,
                            'payload' => (string) $row->payload,
                            'error' => 'Worker lease expired after reaching maximum delivery attempts.',
                            'failed_at' => $nowSql,
                        ]);
                    }
                } else {
                    $guard->update([
                        'status' => 'pending',
                        'available_at' => $nowSql,
                        'locked_at' => null,
                        'locked_by' => null,
                        'last_error' => 'Recovered after worker lease timeout.',
                        'updated_at' => $nowSql,
                    ]);
                }
            }
        });
    }

    private function jobsTable(Connection $conn): string
    {
        return SchemaResolver::qualifyFromConfig($conn, SchemaResolver::SYSTEM, 'queue_jobs');
    }

    private function failedTable(Connection $conn): string
    {
        return SchemaResolver::qualifyFromConfig($conn, SchemaResolver::SYSTEM, 'queue_failed_jobs');
    }

    private function normalizeQueue(string $queue): string
    {
        $trimmed = trim($queue);

        return $trimmed !== '' ? mb_substr($trimmed, 0, 64) : 'default';
    }
}
