<?php

declare(strict_types=1);

namespace Larapi\Core\Application;

use Larapi\Core\Contracts\ApplicationInterface;
use Larapi\Core\Contracts\ContainerInterface;
use Larapi\Core\Contracts\ServiceProviderInterface;

abstract class ServiceProvider implements ServiceProviderInterface
{
    public function register(ContainerInterface $container): void {}

    public function boot(ApplicationInterface $app): void {}
}
