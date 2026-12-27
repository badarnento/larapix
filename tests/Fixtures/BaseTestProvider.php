<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\ContainerInterface;

final class BaseTestProvider extends ServiceProvider
{
    public function register(ContainerInterface $container): void
    {
        LifecycleTracker::$events[] = 'provider:register:base';
        $container->singleton('mod.base.value', static fn(): string => 'from-base');
    }

    public function boot(ApplicationInterface $app): void
    {
        LifecycleTracker::$events[] = 'provider:boot:base';
    }
}
