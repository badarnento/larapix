<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

interface QueueDispatcherInterface
{
    public function dispatch(JobInterface $job, string $queue = 'default'): void;

    public function pop(string $queue = 'default'): ?JobInterface;

    public function size(string $queue = 'default'): int;
}
