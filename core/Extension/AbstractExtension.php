<?php

declare(strict_types=1);

namespace Larapix\Core\Extension;

use Larapix\Core\Application\RuntimeMode;

abstract class AbstractExtension implements ExtensionInterface
{
    public function dependencies(array $config = []): array
    {
        return [];
    }

    public function requiredSymbols(array $config = []): array
    {
        return [];
    }

    public function supportedRuntimes(): array
    {
        return RuntimeMode::cases();
    }

    public function providedServices(): array
    {
        return [];
    }

    public function register(ExtensionContext $context): void {}

    public function boot(ExtensionContext $context): void {}
}
