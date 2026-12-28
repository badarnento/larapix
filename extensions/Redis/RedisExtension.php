<?php

declare(strict_types=1);

namespace Larapix\Extensions\Redis;

use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\Env;
use Larapix\Core\Contracts\RateLimiterStoreInterface;
use Larapix\Core\Extension\AbstractExtension;
use Larapix\Core\Extension\ExtensionContext;

final class RedisExtension extends AbstractExtension
{
    public function name(): string
    {
        return 'redis';
    }

    public function requiredSymbols(array $config = []): array
    {
        return [
            'ext:redis' => 'PHP ext-redis (install php-redis / pecl install redis)',
        ];
    }

    public function providedServices(): array
    {
        return [
            RedisClientInterface::class,
        ];
    }

    public function register(ExtensionContext $context): void
    {
        $host = is_string($context->option('host')) ? $context->option('host') : '127.0.0.1';
        $port = is_int($context->option('port')) ? $context->option('port') : 6379;
        $password = is_string($context->option('password')) ? $context->option('password') : null;
        $database = is_int($context->option('database')) ? $context->option('database') : 0;

        $context->container()->singleton(
            RedisClientInterface::class,
            static fn(): RedisClientInterface => new PhpRedisClient($host, $port, $password, $database),
        );

        if (strtolower(trim($context->config()->string('http.rate_limit.store', 'cache'))) === 'redis') {
            $context->container()->singleton(
                RateLimiterStoreInterface::class,
                static fn(): RateLimiterStoreInterface => new RedisRateLimiterStore(
                    $context->container()->make(RedisClientInterface::class),
                ),
            );
        }
    }

    public function boot(ExtensionContext $context): void
    {
        $isStrictEnv = ! Env::isDevelopmentEnvironment($context->config()->string('app.env', 'production'));
        $password = $context->option('password');

        if ($isStrictEnv && (! is_string($password) || trim($password) === '')) {
            throw new ConfigurationException(
                'REDIS_PASSWORD must be configured outside local/testing environments when FEATURE_REDIS=true.',
            );
        }
    }
}
