<?php

declare(strict_types=1);

namespace Larapix\Core\Services;

use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Http\RequestContext;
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
