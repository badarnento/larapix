<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Extension\AbstractExtension;
use Larapix\Core\Extension\ExtensionContext;
use Larapix\Core\Extension\ExtensionManager;
use Larapix\Extensions\Redis\RedisClientInterface;
use Psr\Log\LoggerInterface;

final class QueueExtension extends AbstractExtension
{
    public function name(): string
    {
        return 'queue';
    }

    public function providedServices(): array
    {
        return [
            QueueDispatcherInterface::class,
            QueueWorker::class,
        ];
    }

    public function register(ExtensionContext $context): void
    {
        $driver = is_string($context->option('driver')) ? strtolower(trim($context->option('driver'))) : 'sync';

        if (! in_array($driver, ['sync', 'memory', 'database', 'redis'], true)) {
            throw new ConfigurationException(sprintf(
                'Unsupported queue driver "%s". Built-in drivers: sync, memory, database, redis. Bind a custom %s implementation for external brokers.',
                $driver,
                QueueDispatcherInterface::class,
            ));
        }

        $config = $context->config();

        if ($driver === 'redis' && ! $context->container()->make(ExtensionManager::class)->isEnabled('redis')) {
            throw new ConfigurationException(
                'QUEUE_DRIVER=redis requires FEATURE_REDIS=true and ext-redis to be enabled.',
            );
        }

        $rawMaxAttempts = $context->option('max_attempts', $config->int('features.queue.max_attempts', 3));
        $rawRetryBackoff = $context->option('retry_backoff_seconds', $config->int('features.queue.retry_backoff_seconds', 30));
        $rawLockTimeout = $context->option('lock_timeout_seconds', $config->int('features.queue.lock_timeout_seconds', 120));

        $maxAttempts = max(1, is_numeric($rawMaxAttempts) ? (int) $rawMaxAttempts : 3);
        $retryBackoff = max(1, is_numeric($rawRetryBackoff) ? (int) $rawRetryBackoff : 30);
        $lockTimeout = max(10, is_numeric($rawLockTimeout) ? (int) $rawLockTimeout : 120);
        $cachePrefix = $config->string('cache.prefix', 'larapix_cache');
        $container = $context->container();

        $container->singleton(QueueDispatcherInterface::class, static function () use (
            $driver,
            $container,
            $maxAttempts,
            $retryBackoff,
            $lockTimeout,
            $cachePrefix,
        ): QueueDispatcherInterface {
            return match ($driver) {
                'memory' => new InMemoryQueueDriver(),
                'sync' => new SyncQueueDriver(),
                'database' => new DatabaseQueueDriver(
                    database: $container->make(DatabaseManager::class),
                    container: $container,
                    serializer: new QueueJobSerializer(),
                    maxAttempts: $maxAttempts,
                    retryBackoffSeconds: $retryBackoff,
                    lockTimeoutSeconds: $lockTimeout,
                ),
                'redis' => new RedisQueueDriver(
                    redis: $container->make(RedisClientInterface::class),
                    container: $container,
                    serializer: new QueueJobSerializer(),
                    maxAttempts: $maxAttempts,
                    prefix: $cachePrefix,
                ),
            };
        });

        $container->singleton(QueueWorker::class, static function () use ($container, $context): QueueWorker {
            return new QueueWorker(
                dispatcher: $container->make(QueueDispatcherInterface::class),
                resettables: $context->resettables(),
                logger: $container->make(LoggerInterface::class),
                container: $container,
            );
        });
    }
}
