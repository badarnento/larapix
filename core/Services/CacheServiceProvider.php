<?php

declare(strict_types=1);

namespace Larapix\Core\Services;

use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\CacheInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\RateLimiterStoreInterface;
use Larapix\Core\Http\Middleware\InMemoryRateLimiterStore;

final class CacheServiceProvider extends ServiceProvider
{
    public function register(ContainerInterface $container): void
    {
        $container->singleton(CacheManager::class, static function () use ($container): CacheManager {
            return new CacheManager(
                config: $container->make(ConfigInterface::class),
                basePath: $container->make(ApplicationInterface::class)->basePath(),
            );
        });

        $container->singleton(
            CacheInterface::class,
            static fn(): CacheInterface => $container->make(CacheManager::class),
        );

        $container->singleton(
            RateLimiterStoreInterface::class,
            static function () use ($container): RateLimiterStoreInterface {
                $config = $container->make(ConfigInterface::class);

                if ($config->string('http.rate_limit.store', 'cache') === 'memory') {
                    return new InMemoryRateLimiterStore();
                }

                return new CacheRateLimiterStore($container->make(CacheInterface::class));
            },
        );
    }
}
