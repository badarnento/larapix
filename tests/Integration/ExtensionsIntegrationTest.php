<?php

declare(strict_types=1);

use Larapix\Core\Application\Application;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Extensions\Filesystem\StorageInterface;
use Larapix\Extensions\Queue\JobInterface;
use Larapix\Extensions\Queue\QueueDispatcherInterface;
use Larapix\Extensions\Queue\QueueWorker;
use Larapix\Extensions\Redis\PhpRedisClient;
use Larapix\Extensions\Redis\RedisClientInterface;
use Larapix\Extensions\Scheduler\SchedulerInterface;

it('processes jobs safely with Queue extension and isolates job failures', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()
        ->withFeatureOverrides(['queue' => ['enabled' => true, 'driver' => 'memory']])
        ->boot(RuntimeMode::QueueWorker);

    $dispatcher = $app->container()->make(QueueDispatcherInterface::class);
    $worker = $app->container()->make(QueueWorker::class);

    $executed = [];

    $dispatcher->dispatch(new class ($executed) implements JobInterface {
        /** @param list<string> $executed */
        public function __construct(private array &$executed) {}

        public function handle(): void
        {
            $this->executed[] = 'job-1';
        }
    });

    $dispatcher->dispatch(new class implements JobInterface {
        public function handle(): void
        {
            throw new RuntimeException('Transient job failure');
        }
    });

    $dispatcher->dispatch(new class ($executed) implements JobInterface {
        /** @param list<string> $executed */
        public function __construct(private array &$executed) {}

        public function handle(): void
        {
            $this->executed[] = 'job-3';
        }
    });

    $count = $worker->work();

    expect($count)->toBe(3)
        ->and($executed)->toBe(['job-1', 'job-3'])
        ->and($dispatcher->size())->toBe(0);
});

it('evaluates cron expressions and executes only due tasks in Scheduler extension', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()
        ->withFeatureOverrides(['scheduler' => ['enabled' => true]])
        ->boot(RuntimeMode::Scheduler);

    $scheduler = $app->container()->make(SchedulerInterface::class);
    $ran = [];

    $scheduler->call('every-minute', '* * * * *', static function () use (&$ran): void {
        $ran[] = 'every-minute';
    });
    $scheduler->call('quarter-hour', '*/15 * * * *', static function () use (&$ran): void {
        $ran[] = 'quarter-hour';
    });
    $scheduler->call('midnight-only', '0 0 * * *', static function () use (&$ran): void {
        $ran[] = 'midnight-only';
    });

    $executedNames = $scheduler->runDue(new DateTimeImmutable('2026-12-26 14:30:00'));

    expect($executedNames)->toBe(['every-minute', 'quarter-hour'])
        ->and($ran)->toBe(['every-minute', 'quarter-hour']);
    expect($scheduler->runDue(new DateTimeImmutable('2026-12-26 14:30:00')))->toBe($executedNames)
        ->and(fn() => $scheduler->call('invalid-zero-step', '*/0 * * * *', static fn() => null))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $scheduler->call('invalid-overflow-step', '*/60 * * * *', static fn() => null))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $scheduler->call('invalid-huge-step', '*/999 * * * *', static fn() => null))->toThrow(InvalidArgumentException::class);

    // 1-based fields (day-of-month, month) anchor steps at 1 (standard cron semantics: 1, 3, 5... and Jan, Apr, Jul, Oct)
    $everyOtherDay = new Larapix\Extensions\Scheduler\ScheduledTask('every-other-day', '0 0 */2 * *', static fn() => null);
    expect($everyOtherDay->isDue(new DateTimeImmutable('2026-01-01 00:00:00')))->toBeTrue()
        ->and($everyOtherDay->isDue(new DateTimeImmutable('2026-01-02 00:00:00')))->toBeFalse()
        ->and($everyOtherDay->isDue(new DateTimeImmutable('2026-01-03 00:00:00')))->toBeTrue();

    $quarterly = new Larapix\Extensions\Scheduler\ScheduledTask('quarterly', '0 0 1 */3 *', static fn() => null);
    expect($quarterly->isDue(new DateTimeImmutable('2026-01-01 00:00:00')))->toBeTrue()
        ->and($quarterly->isDue(new DateTimeImmutable('2026-03-01 00:00:00')))->toBeFalse()
        ->and($quarterly->isDue(new DateTimeImmutable('2026-04-01 00:00:00')))->toBeTrue();
});

it('stores files safely with Filesystem extension and blocks path traversal', function (): void {
    $tempRoot = sys_get_temp_dir() . '/larapix-fs-' . bin2hex(random_bytes(4));

    try {
        /** @var Application $app */
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $app->withoutEnvLoading()
            ->withFeatureOverrides(['filesystem' => ['enabled' => true, 'driver' => 'local', 'root' => $tempRoot]])
            ->boot(RuntimeMode::Http);

        $storage = $app->container()->make(StorageInterface::class);

        expect($storage->put('reports/summary.txt', 'hello-larapix'))->toBeTrue()
            ->and($storage->exists('reports/summary.txt'))->toBeTrue()
            ->and($storage->get('reports/summary.txt'))->toBe('hello-larapix')
            ->and($storage->files('reports'))->toBe(['reports/summary.txt'])
            ->and($storage->delete('reports/summary.txt'))->toBeTrue()
            ->and($storage->exists('reports/summary.txt'))->toBeFalse();

        expect(static fn() => $storage->put('../escape.txt', 'nope'))
            ->toThrow(InvalidArgumentException::class, 'Path traversal is not allowed');
    } finally {
        if (is_dir($tempRoot . '/reports')) {
            rmdir($tempRoot . '/reports');
        }
        if (is_dir($tempRoot)) {
            rmdir($tempRoot);
        }
    }
});

it('keeps Redis extension lazy and never connects on resolve', function (): void {
    if (! extension_loaded('redis')) {
        test()->markTestSkipped('Requires ext-redis on the PHP runtime.');
    }

    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()
        ->withFeatureOverrides(['redis' => ['enabled' => true]])
        ->boot(RuntimeMode::Http);

    $redis = $app->container()->make(RedisClientInterface::class);

    expect($redis)->toBeInstanceOf(PhpRedisClient::class)
        ->and($redis->isConnected())->toBeFalse();
});

it('executes sync dispatch inline and confines pending memory jobs to their dispatcher', function (): void {
    $job = new class implements JobInterface {
        public int $calls = 0;

        public function handle(): void
        {
            $this->calls++;
        }
    };
    (new Larapix\Extensions\Queue\SyncQueueDriver())->dispatch($job);
    $queue = new Larapix\Extensions\Queue\InMemoryQueueDriver();
    $queue->dispatch($job);
    expect($job->calls)->toBe(1)
        ->and((new Larapix\Extensions\Queue\InMemoryQueueDriver())->size())->toBe(0)
        ->and($queue->pop())->toBe($job)
        ->and($queue->size())->toBe(0);
});
