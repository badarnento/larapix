<?php

declare(strict_types=1);

namespace App\Modules\SystemSettings;

use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\CacheInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\EncrypterInterface;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Http\RequestContext;
use Larapix\Extensions\Redis\RedisClientInterface;

final class SystemSettingsServiceProvider extends ServiceProvider
{
    public function register(ContainerInterface $container): void
    {
        $container->singleton(
            SystemSettingsCache::class,
            static function () use ($container): SystemSettingsCache {
                $config = $container->make(ConfigInterface::class);
                $redis = null;

                if ($config->bool('features.redis.enabled', false) && $container->has(RedisClientInterface::class)) {
                    $redis = $container->make(RedisClientInterface::class);
                }

                return new SystemSettingsCache(
                    cache: $container->make(CacheInterface::class),
                    redis: $redis,
                    ttlSeconds: max(1, $config->int('cache.settings_ttl', 300)),
                    prefix: $config->string('cache.prefix', 'larapix_cache'),
                );
            },
        );

        $container->singleton(
            SystemSettingsRepository::class,
            static fn(): SystemSettingsRepository => new SystemSettingsRepository(
                $container->make(DatabaseManager::class),
            ),
        );

        $container->singleton(
            SystemSettingsService::class,
            static fn(): SystemSettingsService => new SystemSettingsService(
                repository: $container->make(SystemSettingsRepository::class),
                cache: $container->make(SystemSettingsCache::class),
                encrypter: $container->make(EncrypterInterface::class),
                database: $container->make(DatabaseManager::class),
                context: $container->make(RequestContext::class),
            ),
        );
    }
}
