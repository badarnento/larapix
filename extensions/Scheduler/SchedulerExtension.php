<?php

declare(strict_types=1);

namespace Larapix\Extensions\Scheduler;

use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Extension\AbstractExtension;
use Larapix\Core\Extension\ExtensionContext;
use Larapix\Core\Services\CacheManager;
use Psr\Log\LoggerInterface;

/**
 * Console/Scheduler-only extension. Never initializes during HTTP requests.
 */
final class SchedulerExtension extends AbstractExtension
{
    public function name(): string
    {
        return 'scheduler';
    }

    public function supportedRuntimes(): array
    {
        return [
            RuntimeMode::Console,
            RuntimeMode::Scheduler,
        ];
    }

    public function providedServices(): array
    {
        return [
            SchedulerInterface::class,
        ];
    }

    public function register(ExtensionContext $context): void
    {
        $container = $context->container();

        $container->singleton(
            SchedulerInterface::class,
            static fn(): SchedulerInterface => new ScheduleRegistry(
                logger: $container->has(LoggerInterface::class) ? $container->make(LoggerInterface::class) : null,
                resettables: $context->resettables(),
                container: $container,
                cache: $container->has(CacheManager::class) ? $container->make(CacheManager::class) : null,
            ),
        );
    }
}
