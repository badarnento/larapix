<?php

declare(strict_types=1);

namespace Larapix\Core\Services;

use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\CacheInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\RateLimiterStoreInterface;
use Larapix\Core\Extension\ExtensionManager;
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
                $driver = strtolower(trim($config->string('http.rate_limit.store', 'cache')));

                return match ($driver) {
                    'memory' => new InMemoryRateLimiterStore(),
                    'cache' => new CacheRateLimiterStore($container->make(CacheManager::class)),
                    'redis' => throw new ConfigurationException(
                        'RATE_LIMIT_STORE=redis requires FEATURE_REDIS=true and an active Redis extension.',
                    ),
                    default => throw new ConfigurationException(sprintf(
                        'Unsupported RATE_LIMIT_STORE "%s". Supported stores: cache, memory, redis.',
                        $driver,
                    )),
                };
            },
        );
    }

    public function boot(ApplicationInterface $app): void
    {
        $driver = strtolower(trim($app->config()->string('http.rate_limit.store', 'cache')));

        if (! in_array($driver, ['cache', 'memory', 'redis'], true)) {
            throw new ConfigurationException(sprintf(
                'Unsupported RATE_LIMIT_STORE "%s". Supported stores: cache, memory, redis.',
                $driver,
            ));
        }

        if ($driver === 'redis') {
            $extensions = $app->container()->make(ExtensionManager::class);

            if (! $extensions->isActive('redis')) {
                throw new ConfigurationException(
                    'RATE_LIMIT_STORE=redis requires FEATURE_REDIS=true and an active Redis extension.',
                );
            }
        }
    }
}
