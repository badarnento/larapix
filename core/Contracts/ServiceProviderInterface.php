<?php

declare(strict_types=1);

namespace Larapix\Core\Contracts;

interface ServiceProviderInterface
{
    public function register(ContainerInterface $container): void;

    public function boot(ApplicationInterface $app): void;
}
