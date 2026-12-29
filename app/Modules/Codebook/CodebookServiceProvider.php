<?php

declare(strict_types=1);

namespace App\Modules\Codebook;

use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\CacheInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Extensions\Redis\RedisClientInterface;

final class CodebookServiceProvider extends ServiceProvider
{
    public function register(ContainerInterface $container): void
    {
        $container->singleton(
            CodebookCache::class,
            static function () use ($container): CodebookCache {
                $config = $container->make(ConfigInterface::class);
                $redis = null;

                if ($config->bool('features.redis.enabled', false) && $container->has(RedisClientInterface::class)) {
                    $redis = $container->make(RedisClientInterface::class);
                }

                return new CodebookCache(
                    cache: $container->make(CacheInterface::class),
                    redis: $redis,
                    ttlSeconds: max(1, $config->int('cache.codebook_ttl', 300)),
                    prefix: $config->string('cache.prefix', 'larapix_cache'),
                );
            },
        );

        $container->singleton(
            CodebookRepository::class,
            static fn(): CodebookRepository => new CodebookRepository(
                $container->make(DatabaseManager::class),
            ),
        );

        $container->singleton(
            CodebookService::class,
            static fn(): CodebookService => new CodebookService(
                repository: $container->make(CodebookRepository::class),
                cache: $container->make(CodebookCache::class),
                database: $container->make(DatabaseManager::class),
            ),
        );
    }
}
