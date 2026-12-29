<?php

declare(strict_types=1);

namespace Larapix\Core\Module;

use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\ServiceProviderInterface;
use Larapix\Core\Http\Router;

final class ModuleManager
{
    /** @var list<ModuleManifest> */
    private array $discovered = [];

    /** @var array<string, ModuleManifest> */
    private array $manifests = [];

    /** @var list<ModuleManifest> */
    private array $orderedEnabled = [];

    /** @var list<ServiceProviderInterface> */
    private array $registeredProviders = [];

    public function __construct(
        private readonly ModuleDiscovery $discovery = new ModuleDiscovery(),
        private readonly ModuleDependencyResolver $resolver = new ModuleDependencyResolver(),
    ) {}

    /**
     * @param  list<string|ModuleManifest>  $explicitEntries
     * @param  list<string>  $scanDirectories
     */
    public function discover(
        array $explicitEntries = [],
        ?string $cacheFile = null,
        array $scanDirectories = [],
        ?string $composerInstalledJson = null,
    ): void {
        $this->discovered = $this->discovery->discover(
            explicitEntries: $explicitEntries,
            cacheFile: $cacheFile,
            scanDirectories: $scanDirectories,
            composerInstalledJson: $composerInstalledJson,
        );
    }

    /**
     * @param  list<string>  $availableCapabilities
     */
    public function validate(array $availableCapabilities = []): void
    {
        $this->orderedEnabled = $this->resolver->resolve($this->discovered, $availableCapabilities);
        $this->manifests = [];

        foreach ($this->discovered as $manifest) {
            $this->manifests[$manifest->name] = $manifest;
        }
    }

    public function register(ApplicationInterface $app): void
    {
        $this->registeredProviders = [];

        foreach ($this->orderedEnabled as $manifest) {
            if ($manifest->config !== null) {
                $this->loadModuleConfig($manifest, $app);
            }

            foreach ($manifest->providers as $providerClass) {
                $provider = $app->container()->make($providerClass);
                $provider->register($app->container());
                $this->registeredProviders[] = $provider;
            }
        }
    }

    public function registerRoutes(Router $router): void
    {
        foreach ($this->orderedEnabled as $manifest) {
            if ($manifest->routes !== null) {
                $router->loadRoutesFile($manifest->routes);
            }
        }
    }

    public function boot(ApplicationInterface $app): void
    {
        foreach ($this->registeredProviders as $provider) {
            $provider->boot($app);
        }
    }

    /**
     * @return list<ModuleManifest>
     */
    public function all(): array
    {
        return array_values($this->manifests);
    }

    /**
     * Returns enabled modules in deterministic dependency-resolved boot order.
     *
     * @return list<ModuleManifest>
     */
    public function enabled(): array
    {
        return $this->orderedEnabled;
    }

    /**
     * @return list<ModuleManifest>
     */
    public function disabled(): array
    {
        return array_values(array_filter(
            $this->manifests,
            static fn(ModuleManifest $manifest): bool => ! $manifest->enabled,
        ));
    }

    public function has(string $name): bool
    {
        return isset($this->manifests[$name]);
    }

    public function isEnabled(string $name): bool
    {
        return isset($this->manifests[$name]) && $this->manifests[$name]->enabled;
    }

    public function get(string $name): ?ModuleManifest
    {
        return $this->manifests[$name] ?? null;
    }

    /**
     * Returns migration directories declared by currently enabled modules in boot order.
     * Disabled modules are omitted without touching any existing database tables or data.
     *
     * @return list<string>
     */
    public function migrationPaths(): array
    {
        $paths = [];

        foreach ($this->orderedEnabled as $manifest) {
            if ($manifest->migrations !== null && is_dir($manifest->migrations)) {
                $paths[] = $manifest->migrations;
            }
        }

        return array_values(array_unique($paths));
    }

    public function discovery(): ModuleDiscovery
    {
        return $this->discovery;
    }

    private function loadModuleConfig(ModuleManifest $manifest, ApplicationInterface $app): void
    {
        $path = $manifest->config;

        if ($path === null || ! is_file($path) || ! is_readable($path)) {
            throw ModuleException::invalidManifest(
                $path ?? $manifest->name,
                sprintf('Configured module config file for "%s" is not readable.', $manifest->name),
            );
        }

        $data = require $path;

        if (! is_array($data)) {
            throw ModuleException::invalidManifest(
                $path,
                sprintf('Module config file for "%s" must return an array.', $manifest->name),
            );
        }

        $app->config()->set('modules.' . $manifest->name, $data);
    }
}
