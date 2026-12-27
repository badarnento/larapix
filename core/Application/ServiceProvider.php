<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\ServiceProviderInterface;

abstract class ServiceProvider implements ServiceProviderInterface
{
    public function register(ContainerInterface $container): void {}

    public function boot(ApplicationInterface $app): void {}
}
