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

it('executes live PhpRedisClient operations, reconnect recovery, and atomic RedisRateLimiterStore Lua script', function (): void {
    if (! extension_loaded('redis')) {
        test()->markTestSkipped('Requires ext-redis on the PHP runtime.');
    }

    if (getenv('LARAPIX_TEST_REDIS') !== '1') {
        test()->markTestSkipped('Set LARAPIX_TEST_REDIS=1 with a running Redis server to execute live Redis integration tests.');
    }

    $host = getenv('REDIS_HOST') ?: '127.0.0.1';
    $port = (int) (getenv('REDIS_PORT') ?: 6379);
    $password = getenv('REDIS_PASSWORD');
    $client = new PhpRedisClient(
        host: $host,
        port: $port,
        password: is_string($password) && $password !== '' ? $password : null,
    );

    $key = 'larapix:it:' . bin2hex(random_bytes(6));

    try {
        expect($client->ping())->toBeTrue()
            ->and($client->set($key, 'ok', 30))->toBeTrue()
            ->and($client->exists($key))->toBeTrue()
            ->and($client->get($key))->toBe('ok');

        // Disconnect and verify transparent lazy reconnect
        $client->disconnect();
        expect($client->isConnected())->toBeFalse()
            ->and($client->ping())->toBeTrue()
            ->and($client->delete($key))->toBeTrue()
            ->and($client->exists($key))->toBeFalse();

        // Atomic Lua rate limiter hits and clear
        $limiter = new Larapix\Extensions\Redis\RedisRateLimiterStore($client);
        $bucketKey = 'it-bucket-' . bin2hex(random_bytes(4));

        try {
            $h1 = $limiter->hit($bucketKey, 30);
            $h2 = $limiter->hit($bucketKey, 30);
            $h3 = $limiter->hit($bucketKey, 30);

            expect($h1['attempts'])->toBe(1)
                ->and($h2['attempts'])->toBe(2)
                ->and($h3['attempts'])->toBe(3)
                ->and($h3['reset_at'])->toBeGreaterThanOrEqual(time());

            $limiter->clear($bucketKey);
            expect($limiter->hit($bucketKey, 30)['attempts'])->toBe(1);
        } finally {
            $limiter->clear($bucketKey);
        }
    } finally {
        $client->delete($key);
        $client->disconnect();
    }
});

it('rejects QUEUE_DRIVER=redis fail-fast when FEATURE_REDIS is disabled', function (): void {
    /** @var Application $app */
    $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
    $app->withoutEnvLoading()
        ->withFeatureOverrides(['queue' => ['enabled' => true, 'driver' => 'redis']]);

    expect(static fn() => $app->boot(RuntimeMode::QueueWorker))
        ->toThrow(\Larapix\Core\Application\LifecycleException::class, 'QUEUE_DRIVER=redis requires FEATURE_REDIS=true');
});

it('runs persistent DatabaseQueueDriver end-to-end with migrations, JSON serialization, backoff retries, dead-letter, and CLI commands', function (): void {
    \Tests\Fixtures\SampleSerializableJob::$executed = [];
    \Tests\Fixtures\SampleSerializableJob::$shouldFail = false;

    $root = dirname(__DIR__, 2);
    /** @var Application $app */
    $app = require $root . '/bootstrap/app.php';
    $app->withoutEnvLoading()
        ->withFeatureOverrides([
            'queue' => [
                'enabled' => true,
                'driver' => 'database',
                'max_attempts' => 2,
                'retry_backoff_seconds' => 10,
            ],
        ])
        ->boot(RuntimeMode::Console);

    // Override config for DatabaseServiceProvider's MigrationRunner queue-migration resolver
    $app->config()->set('features.queue.enabled', true);
    $app->config()->set('features.queue.driver', 'database');

    $app->container()->make(\Larapix\Core\Database\MigrationRunner::class)->migrate();
    $db = $app->container()->make(\Larapix\Core\Database\DatabaseManager::class);

    expect($db->schema()->hasTable('queue_jobs'))->toBeTrue()
        ->and($db->schema()->hasTable('queue_failed_jobs'))->toBeTrue();

    $dispatcher = $app->container()->make(QueueDispatcherInterface::class);
    $worker = $app->container()->make(QueueWorker::class);

    // Rejects non-serializable anonymous JobInterface (no unsafe PHP serialize!)
    expect(static fn() => $dispatcher->dispatch(new class implements JobInterface {
        public function handle(): void {}
    }))->toThrow(InvalidArgumentException::class, 'SerializableJobInterface');

    // 1. Dispatch & process via `queue:work --once`
    $dispatcher->dispatch(new \Tests\Fixtures\SampleSerializableJob('invoice-100'), 'emails');
    expect($dispatcher->size('emails'))->toBe(1);

    $workCmd = new \Symfony\Component\Console\Tester\CommandTester(
        new \Larapix\Extensions\Queue\Commands\QueueWorkCommand($app->container()),
    );
    expect($workCmd->execute(['--queue' => 'emails', '--once' => true]))->toBe(\Symfony\Component\Console\Command\Command::SUCCESS)
        ->and(\Tests\Fixtures\SampleSerializableJob::$executed)->toBe(['invoice-100'])
        ->and($dispatcher->size('emails'))->toBe(0);

    // 2. Failure -> retry with backoff -> dead-letter with Bearer redaction -> queue:failed -> queue:retry --all
    \Tests\Fixtures\SampleSerializableJob::$shouldFail = true;
    $dispatcher->dispatch(new \Tests\Fixtures\SampleSerializableJob('invoice-fail'), 'emails');

    $now = time();
    expect($worker->runNext('emails', 'w1', $now))->toBeTrue();
    expect($db->connection()->table('queue_jobs')->where('queue', 'emails')->value('attempts'))->toBe(1)
        ->and($db->connection()->table('queue_failed_jobs')->count())->toBe(0);

    // Second attempt after backoff -> exhausted -> moved to queue_failed_jobs with redacted error
    expect($worker->runNext('emails', 'w1', $now + 60))->toBeTrue();
    expect($db->connection()->table('queue_jobs')->count())->toBe(0)
        ->and($db->connection()->table('queue_failed_jobs')->count())->toBe(1);

    $failedRow = $db->connection()->table('queue_failed_jobs')->first();
    expect((string) $failedRow->error)->toContain('Bearer [REDACTED]')
        ->and((string) $failedRow->error)->not->toContain('secretTok99');

    $failedCmd = new \Symfony\Component\Console\Tester\CommandTester(
        new \Larapix\Extensions\Queue\Commands\QueueFailedCommand($app->container()),
    );
    expect($failedCmd->execute(['--queue' => 'emails']))->toBe(\Symfony\Component\Console\Command\Command::SUCCESS)
        ->and($failedCmd->getDisplay())->toContain('SampleSerializableJob');

    \Tests\Fixtures\SampleSerializableJob::$shouldFail = false;
    $retryCmd = new \Symfony\Component\Console\Tester\CommandTester(
        new \Larapix\Extensions\Queue\Commands\QueueRetryCommand($app->container()),
    );
    expect($retryCmd->execute(['--all' => true, '--queue' => 'emails']))->toBe(\Symfony\Component\Console\Command\Command::SUCCESS)
        ->and($db->connection()->table('queue_failed_jobs')->count())->toBe(0)
        ->and($dispatcher->size('emails'))->toBe(1);

    expect($workCmd->execute(['--queue' => 'emails', '--once' => true]))->toBe(\Symfony\Component\Console\Command\Command::SUCCESS)
        ->and(\Tests\Fixtures\SampleSerializableJob::$executed)->toBe(['invoice-100', 'invoice-fail']);
})->skip(! extension_loaded('pdo_sqlite'), 'Requires ext-pdo_sqlite on the PHP runtime.');

it('runs RedisQueueDriver end-to-end with prefixed keys, JSON payloads, retries, and dead-letter recovery', function (): void {
    \Tests\Fixtures\SampleSerializableJob::$executed = [];
    \Tests\Fixtures\SampleSerializableJob::$shouldFail = false;

    $lists = [];
    $fakeRedis = new class ($lists) implements RedisClientInterface {
        /** @param array<string, list<string>> $lists */
        public function __construct(private array &$lists) {}

        public function get(string $key): ?string
        {
            return null;
        }

        public function set(string $key, string $value, ?int $ttlSeconds = null): bool
        {
            return true;
        }

        public function delete(string $key): bool
        {
            unset($this->lists[$key]);

            return true;
        }

        public function exists(string $key): bool
        {
            return isset($this->lists[$key]);
        }

        public function ping(): bool
        {
            return true;
        }

        public function evalScript(string $script, array $args = [], int $numKeys = 0): mixed
        {
            $key = (string) ($args[0] ?? '');

            if (str_contains($script, "redis.call('RPUSH'") && ! str_contains($script, 'failedKey')) {
                $this->lists[$key][] = (string) ($args[1] ?? '');

                return count($this->lists[$key]);
            }

            if (str_contains($script, "redis.call('LPOP'")) {
                if (! isset($this->lists[$key]) || $this->lists[$key] === []) {
                    return null;
                }

                return array_shift($this->lists[$key]);
            }

            if (str_contains($script, "redis.call('LLEN'")) {
                return count($this->lists[$key] ?? []);
            }

            if (str_contains($script, "redis.call('LRANGE'") && ! str_contains($script, 'failedKey')) {
                $limit = (int) ($args[1] ?? 50);

                return array_slice($this->lists[$key] ?? [], 0, $limit);
            }

            if (str_contains($script, 'failedKey')) {
                $failedKey = (string) $args[0];
                $pendingKey = (string) $args[1];
                $targetId = (string) ($args[2] ?? '');
                $kept = [];
                $retried = 0;

                foreach ($this->lists[$failedKey] ?? [] as $raw) {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded) && ($targetId === '' || (string) ($decoded['id'] ?? '') === $targetId)) {
                        $this->lists[$pendingKey][] = json_encode([
                            'id' => $decoded['id'],
                            'job_class' => $decoded['job_class'],
                            'payload' => $decoded['payload'],
                            'attempts' => 0,
                            'max_attempts' => $decoded['max_attempts'] ?? 3,
                        ], JSON_THROW_ON_ERROR);
                        $retried++;
                    } else {
                        $kept[] = $raw;
                    }
                }
                $this->lists[$failedKey] = $kept;

                return $retried;
            }

            return null;
        }

        public function disconnect(): void {}
    };

    $container = new \Larapix\Core\Application\ContainerAdapter();
    $driver = new \Larapix\Extensions\Queue\RedisQueueDriver(
        redis: $fakeRedis,
        container: $container,
        maxAttempts: 2,
        prefix: 'app_one',
    );
    $worker = new QueueWorker(
        dispatcher: $driver,
        resettables: new \Larapix\Core\Http\ResettableRegistry(),
        logger: new \Psr\Log\NullLogger(),
        container: $container,
    );

    // 1. Dispatch & process
    $driver->dispatch(new \Tests\Fixtures\SampleSerializableJob('redis-1'), 'jobs');
    expect($driver->size('jobs'))->toBe(1)
        ->and(array_keys($lists))->toContain('app_one:queue:jobs:pending');

    expect($worker->work('jobs', 10))->toBe(1)
        ->and(\Tests\Fixtures\SampleSerializableJob::$executed)->toBe(['redis-1']);

    // 2. Fail twice -> dead-letter -> retry -> succeed
    \Tests\Fixtures\SampleSerializableJob::$shouldFail = true;
    $driver->dispatch(new \Tests\Fixtures\SampleSerializableJob('redis-fail'), 'jobs');
    expect($worker->runNext('jobs'))->toBeTrue()
        ->and($driver->size('jobs'))->toBe(1)
        ->and($driver->listFailed('jobs'))->toBe([]);

    expect($worker->runNext('jobs'))->toBeTrue()
        ->and($driver->size('jobs'))->toBe(0)
        ->and($driver->listFailed('jobs'))->toHaveCount(1);

    \Tests\Fixtures\SampleSerializableJob::$shouldFail = false;
    expect($driver->retryFailed(null, 'jobs'))->toBe(1)
        ->and($worker->work('jobs', 10))->toBe(1)
        ->and(\Tests\Fixtures\SampleSerializableJob::$executed)->toBe(['redis-1', 'redis-fail']);
});
