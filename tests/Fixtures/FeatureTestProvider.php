<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Larapi\Core\Application\ServiceProvider;
use Larapi\Core\Contracts\ApplicationInterface;
use Larapi\Core\Contracts\ContainerInterface;

final class FeatureTestProvider extends ServiceProvider
{
    public function register(ContainerInterface $container): void
    {
        LifecycleTracker::$events[] = 'provider:register:feature';
        $container->singleton('mod.feature.value', static fn(): string => $container->make('mod.base.value') . '+feature');
    }

    public function boot(ApplicationInterface $app): void
    {
        LifecycleTracker::$events[] = 'provider:boot:feature';
    }
}
