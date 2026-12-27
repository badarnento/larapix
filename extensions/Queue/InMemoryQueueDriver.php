<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

final class InMemoryQueueDriver implements QueueDispatcherInterface
{
    /** @var array<string, list<JobInterface>> */
    private array $queues = [];

    public function dispatch(JobInterface $job, string $queue = 'default'): void
    {
        $this->queues[$queue][] = $job;
    }

    public function pop(string $queue = 'default'): ?JobInterface
    {
        if (! isset($this->queues[$queue]) || $this->queues[$queue] === []) {
            return null;
        }

        return array_shift($this->queues[$queue]);
    }

    public function size(string $queue = 'default'): int
    {
        return count($this->queues[$queue] ?? []);
    }
}
