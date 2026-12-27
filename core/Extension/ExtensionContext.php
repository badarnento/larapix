<?php

declare(strict_types=1);

namespace Larapix\Core\Extension;

use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\ResettableRegistry;

final readonly class ExtensionContext
{
    /**
     * @param  array<string, mixed>  $extensionConfig
     */
    public function __construct(
        private ApplicationInterface $application,
        private RuntimeMode $runtimeMode,
        private array $extensionConfig,
    ) {}

    public function application(): ApplicationInterface
    {
        return $this->application;
    }

    public function container(): ContainerInterface
    {
        return $this->application->container();
    }

    public function config(): ConfigInterface
    {
        return $this->application->config();
    }

    public function runtimeMode(): RuntimeMode
    {
        return $this->runtimeMode;
    }

    /**
     * Resolves HttpKernel lazily on demand so non-HTTP extensions never construct it.
     */
    public function httpKernel(): ?HttpKernel
    {
        if ($this->runtimeMode !== RuntimeMode::Http) {
            return null;
        }

        $container = $this->application->container();

        return $container->bound(HttpKernel::class)
            ? $container->make(HttpKernel::class)
            : null;
    }

    public function resettables(): ResettableRegistry
    {
        return $this->application->container()->make(ResettableRegistry::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function extensionConfig(): array
    {
        return $this->extensionConfig;
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return $this->extensionConfig[$key] ?? $default;
    }
}
