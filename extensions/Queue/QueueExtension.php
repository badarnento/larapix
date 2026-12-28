<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Extension\AbstractExtension;
use Larapix\Core\Extension\ExtensionContext;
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

        if (! in_array($driver, ['sync', 'memory'], true)) {
            throw new ConfigurationException(sprintf(
                'Unsupported queue driver "%s". Built-in drivers: sync, memory. Bind a custom %s implementation for external brokers.',
                $driver,
                QueueDispatcherInterface::class,
            ));
        }

        $container = $context->container();

        $container->singleton(QueueDispatcherInterface::class, static function () use ($driver): QueueDispatcherInterface {
            return match ($driver) {
                'memory' => new InMemoryQueueDriver(),
                'sync' => new SyncQueueDriver(),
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
