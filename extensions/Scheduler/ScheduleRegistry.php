<?php

declare(strict_types=1);

namespace Larapix\Extensions\Scheduler;

use Closure;
use DateTimeImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\LockProvider;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Http\ResettableRegistry;
use Larapix\Core\Services\CacheManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Isolated cron scheduler registry.
 *
 * Executes each due task inside its own try/catch/finally boundary so one failing
 * task never aborts remaining tasks and per-task container/resettable state is always
 * cleaned up. Supports optional per-task overlap prevention via LockProvider.
 */
final class ScheduleRegistry implements SchedulerInterface
{
    /** @var list<array{task: ScheduledTask, without_overlapping: bool, lock_ttl: int}> */
    private array $entries = [];

    public function __construct(
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ResettableRegistry $resettables = null,
        private readonly ?ContainerInterface $container = null,
        private readonly ?CacheManager $cache = null,
    ) {}

    public function call(
        string $name,
        string $expression,
        Closure $callback,
        bool $withoutOverlapping = false,
        int $lockTtlSeconds = 300,
    ): ScheduledTask {
        $task = new ScheduledTask($name, $expression, $callback);
        $this->entries[] = [
            'task' => $task,
            'without_overlapping' => $withoutOverlapping,
            'lock_ttl' => max(1, $lockTtlSeconds),
        ];

        return $task;
    }

    public function tasks(): array
    {
        return array_map(static fn(array $entry): ScheduledTask => $entry['task'], $this->entries);
    }

    public function dueTasks(?DateTimeImmutable $now = null): array
    {
        $timestamp = $now ?? new DateTimeImmutable();

        return array_values(array_filter(
            $this->tasks(),
            static fn(ScheduledTask $task): bool => $task->isDue($timestamp),
        ));
    }

    public function runDue(?DateTimeImmutable $now = null): array
    {
        $timestamp = $now ?? new DateTimeImmutable();
        $executed = [];

        foreach ($this->entries as $entry) {
            $task = $entry['task'];

            if (! $task->isDue($timestamp)) {
                continue;
            }

            if ($this->runIsolated($task, $entry['without_overlapping'], $entry['lock_ttl'])) {
                $executed[] = $task->name;
            }
        }

        return $executed;
    }

    private function runIsolated(ScheduledTask $task, bool $withoutOverlapping, int $lockTtlSeconds): bool
    {
        $lock = null;

        if ($withoutOverlapping) {
            if ($this->cache === null) {
                $this->logger?->error('Scheduled task skipped: withoutOverlapping requires an atomic LockProvider cache backend.', [
                    'task' => $task->name,
                ]);

                return false;
            }

            $store = $this->cache->store()->getStore();

            if ($store instanceof ArrayStore) {
                $this->logger?->error('Scheduled task skipped: ArrayStore is process-local and cannot enforce cross-process withoutOverlapping locks.', [
                    'task' => $task->name,
                    'store' => $store::class,
                ]);

                return false;
            }

            if (! $store instanceof LockProvider) {
                $this->logger?->error('Scheduled task skipped: configured cache store does not support atomic locks.', [
                    'task' => $task->name,
                    'store' => $store::class,
                ]);

                return false;
            }

            $lock = $store->lock('scheduler:task:' . sha1($task->name), $lockTtlSeconds);

            if (! $lock->get()) {
                return false;
            }
        }

        $resetFailure = null;

        try {
            $task->run();

            return true;
        } catch (Throwable $exception) {
            $this->logger?->error('Scheduled task failed', [
                'task' => $task->name,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return false;
        } finally {
            try {
                $this->resettables?->resetAll();
            } catch (Throwable $resetException) {
                $resetFailure = $resetException;
                $this->logger?->error('Scheduled task state reset failed; aborting remaining batch.', [
                    'task' => $task->name,
                    'exception' => $resetException::class,
                    'error' => $resetException->getMessage(),
                ]);
            } finally {
                $this->container?->forgetScopedInstances();
                $lock?->release();
            }

            if ($resetFailure !== null) {
                throw $resetFailure;
            }
        }
    }
}
