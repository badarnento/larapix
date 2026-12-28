<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Http\ResettableRegistry;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Isolated queue worker that resets per-execution state, flushes scoped container
 * bindings, periodically collects cycles, and catches job failures so a single broken
 * job never corrupts subsequent jobs.
 */
final class QueueWorker
{
    public function __construct(
        private readonly QueueDispatcherInterface $dispatcher,
        private readonly ResettableRegistry $resettables,
        private readonly LoggerInterface $logger,
        private readonly ?ContainerInterface $container = null,
    ) {}

    public function runNext(string $queue = 'default'): bool
    {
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
            try {
                $this->resettables->resetAll();
            } finally {
                $this->container?->forgetScopedInstances();
            }
        }

        return true;
    }

    public function work(string $queue = 'default', int $maxJobs = 100): int
    {
        $processed = 0;

        while ($maxJobs <= 0 || $processed < $maxJobs) {
            if (! $this->runNext($queue)) {
                break;
            }

            $processed++;

            if ($processed % 100 === 0) {
                gc_collect_cycles();
            }
        }

        return $processed;
    }
}
