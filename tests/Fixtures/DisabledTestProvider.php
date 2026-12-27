<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\ContainerInterface;

final class DisabledTestProvider extends ServiceProvider
{
    public function register(ContainerInterface $container): void
    {
        LifecycleTracker::$events[] = 'provider:register:disabled';
        $container->singleton('mod.disabled.value', static fn(): string => 'should-never-exist');
    }
}
