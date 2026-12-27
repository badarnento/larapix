<?php

declare(strict_types=1);

namespace Larapix\Core\Contracts;

use Larapix\Core\Application\RuntimeMode;

interface ApplicationInterface
{
    public function basePath(string $path = ''): string;

    public function configPath(string $path = ''): string;

    public function storagePath(string $path = ''): string;

    public function environment(): string;

    public function isDebug(): bool;

    public function isBooted(): bool;

    public function runtimeMode(): RuntimeMode;

    public function container(): ContainerInterface;

    public function config(): ConfigInterface;

    public function boot(RuntimeMode $mode = RuntimeMode::Http): void;
}
