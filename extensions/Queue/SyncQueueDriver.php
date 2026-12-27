<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

final class SyncQueueDriver implements QueueDispatcherInterface
{
    public function dispatch(JobInterface $job, string $queue = 'default'): void
    {
        $job->handle();
    }

    public function pop(string $queue = 'default'): ?JobInterface
    {
        return null;
    }

    public function size(string $queue = 'default'): int
    {
        return 0;
    }
}
