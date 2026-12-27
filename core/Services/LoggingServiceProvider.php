<?php

declare(strict_types=1);

namespace Larapi\Core\Services;

use Larapi\Core\Application\ServiceProvider;
use Larapi\Core\Contracts\ApplicationInterface;
use Larapi\Core\Contracts\ConfigInterface;
use Larapi\Core\Contracts\ContainerInterface;
use Larapi\Core\Http\RequestContext;
use Psr\Log\LoggerInterface;

final class LoggingServiceProvider extends ServiceProvider
{
    public function register(ContainerInterface $container): void
    {
        $container->singleton(LoggerInterface::class, static function () use ($container): LoggerInterface {
            $app = $container->make(ApplicationInterface::class);
            $config = $container->make(ConfigInterface::class);
            $context = $container->make(RequestContext::class);

            return (new LoggerFactory($config, $context, $app->storagePath('logs')))->create();
        });
    }
}
