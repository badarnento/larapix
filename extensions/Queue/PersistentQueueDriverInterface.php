<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

use Throwable;

/**
 * Extended contract for durable queue drivers (`database`, `redis`) supporting
 * worker claiming, acknowledgment, retry/dead-letter transitions, and failed-job inspection.
 */
interface PersistentQueueDriverInterface extends QueueDispatcherInterface
{
    public function claim(string $queue = 'default', ?string $workerId = null, ?int $nowTimestamp = null): ?ClaimedJob;

    public function ack(ClaimedJob $claimed): void;

    /**
     * Records a failed execution, scheduling a retry if attempts remain or moving
     * the job to the dead-letter store once exhausted.
     *
     * @return 'retried'|'failed'|'skipped'
     */
    public function fail(ClaimedJob $claimed, Throwable $exception, ?int $nowTimestamp = null): string;

    /**
     * @return list<array{id: string, queue: string, job_class: string, error: string, failed_at: string}>
     */
    public function listFailed(?string $queue = null, int $limit = 50): array;

    /**
     * Re-queues one failed job (`$id !== null`) or all failed jobs (optionally filtered by `$queue`).
     */
    public function retryFailed(?string $id = null, ?string $queue = null): int;
}
