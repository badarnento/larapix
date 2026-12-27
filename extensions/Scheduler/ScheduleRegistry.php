<?php

declare(strict_types=1);

namespace Larapix\Extensions\Scheduler;

use Closure;
use DateTimeImmutable;

final class ScheduleRegistry implements SchedulerInterface
{
    /** @var list<ScheduledTask> */
    private array $tasks = [];

    public function call(string $name, string $expression, Closure $callback): ScheduledTask
    {
        $task = new ScheduledTask($name, $expression, $callback);
        $this->tasks[] = $task;

        return $task;
    }

    public function tasks(): array
    {
        return $this->tasks;
    }

    public function dueTasks(?DateTimeImmutable $now = null): array
    {
        $timestamp = $now ?? new DateTimeImmutable();

        return array_values(array_filter(
            $this->tasks,
            static fn(ScheduledTask $task): bool => $task->isDue($timestamp),
        ));
    }

    public function runDue(?DateTimeImmutable $now = null): array
    {
        $executed = [];

        foreach ($this->dueTasks($now) as $task) {
            $task->run();
            $executed[] = $task->name;
        }

        return $executed;
    }
}
