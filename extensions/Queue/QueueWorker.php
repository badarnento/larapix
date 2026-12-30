<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Http\ResettableRegistry;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Isolated queue worker that executes jobs safely, supports persistent driver
 * ack/retry/dead-letter lifecycles, resets per-execution state, flushes scoped
 * container bindings, and periodically collects GC cycles.
 */
final class QueueWorker
{
    public function __construct(
        private readonly QueueDispatcherInterface $dispatcher,
        private readonly ResettableRegistry $resettables,
        private readonly LoggerInterface $logger,
        private readonly ?ContainerInterface $container = null,
    ) {}

    public function runNext(string $queue = 'default', ?string $workerId = null, ?int $nowTimestamp = null): bool
    {
        if ($this->dispatcher instanceof PersistentQueueDriverInterface) {
            $claimed = $this->dispatcher->claim($queue, $workerId, $nowTimestamp);

            if ($claimed === null) {
                return false;
            }

            try {
                if ($claimed->deserializationError !== null) {
                    throw $claimed->deserializationError;
                }

                if ($claimed->job === null) {
                    throw new RuntimeException('Claimed queue job could not be instantiated.');
                }

                $claimed->job->handle();
                $this->dispatcher->ack($claimed);
            } catch (Throwable $exception) {
                $outcome = $this->dispatcher->fail($claimed, $exception, $nowTimestamp);

                $this->logger->error('Queue job execution failed', [
                    'queue' => $claimed->queue,
                    'job_id' => $claimed->id,
                    'job' => $claimed->jobClass,
                    'attempts' => $claimed->attempts,
                    'max_attempts' => $claimed->maxAttempts,
                    'outcome' => $outcome,
                    'error' => $exception->getMessage(),
                ]);
            } finally {
                $this->resetExecutionState();
            }

            return true;
        }

        $job = $this->dispatcher->pop($queue);

        if ($job === null) {
            return false;
        }

        try {
            $job->handle();
        } catch (Throwable $exception) {
            $this->logger->error('Queue job execution failed', [
                'queue' => $queue,
                'job' => $job::class,
                'error' => $exception->getMessage(),
            ]);
        } finally {
            $this->resetExecutionState();
        }

        return true;
    }

    public function work(string $queue = 'default', int $maxJobs = 100, ?string $workerId = null, ?int $nowTimestamp = null): int
    {
        $processed = 0;

        while ($maxJobs <= 0 || $processed < $maxJobs) {
            if (! $this->runNext($queue, $workerId, $nowTimestamp)) {
                break;
            }

            $processed++;

            if ($processed % 100 === 0) {
                gc_collect_cycles();
            }
        }

        return $processed;
    }

    private function resetExecutionState(): void
    {
        try {
            $this->resettables->resetAll();
        } finally {
            $this->container?->forgetScopedInstances();
        }
    }
}
