<?php

declare(strict_types=1);

namespace Larapix\Extensions\Scheduler;

use Closure;
use DateTimeImmutable;

interface SchedulerInterface
{
    /**
     * @param  Closure(): void  $callback
     */
    public function call(string $name, string $expression, Closure $callback): ScheduledTask;

    /**
     * @return list<ScheduledTask>
     */
    public function tasks(): array;

    /**
     * @return list<ScheduledTask>
     */
    public function dueTasks(?DateTimeImmutable $now = null): array;

    /**
     * @return list<string> Names of executed tasks
     */
    public function runDue(?DateTimeImmutable $now = null): array;
}
