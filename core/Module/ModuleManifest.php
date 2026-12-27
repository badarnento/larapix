<?php

declare(strict_types=1);

namespace Larapix\Core\Module;

use Larapix\Core\Contracts\ServiceProviderInterface;

final readonly class ModuleManifest
{
    /**
     * @param  list<string>  $dependencies
     * @param  list<class-string<ServiceProviderInterface>>  $providers
     */
    public function __construct(
        public string $name,
        public string $version,
        public bool $enabled,
        public array $dependencies,
        public array $providers,
        public ?string $routes,
        public ?string $config,
        public string $basePath,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data, string $basePath, string $sourceLabel = 'manifest'): self
    {
        $name = $data['name'] ?? null;

        if (! is_string($name) || preg_match('/^[a-z][a-z0-9_-]*$/', $name) !== 1) {
            throw ModuleException::invalidManifest(
                $sourceLabel,
                'Field "name" must be a lowercase slug starting with a letter (a-z, 0-9, _, -).',
            );
        }

        $version = $data['version'] ?? '1.0.0';

        if (! is_string($version) || trim($version) === '') {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "version" must be a non-empty string.');
        }

        $enabled = $data['enabled'] ?? true;

        if (! is_bool($enabled)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "enabled" must be a boolean.');
        }

        $rawDependencies = $data['dependencies'] ?? [];

        if (! is_array($rawDependencies)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "dependencies" must be a list of strings.');
        }

        $dependencies = [];

        foreach ($rawDependencies as $dependency) {
            if (! is_string($dependency) || trim($dependency) === '') {
                throw ModuleException::invalidManifest($sourceLabel, 'Each dependency must be a non-empty string.');
            }

            $dependencies[] = $dependency;
        }

        $rawProviders = $data['providers'] ?? [];

        if (! is_array($rawProviders)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "providers" must be a list of ServiceProviderInterface class names.');
        }

        /** @var list<class-string<ServiceProviderInterface>> $providers */
        $providers = [];

        foreach ($rawProviders as $provider) {
            if (! is_string($provider) || ! class_exists($provider) || ! is_subclass_of($provider, ServiceProviderInterface::class)) {
                throw ModuleException::invalidManifest(
                    $sourceLabel,
                    sprintf('Provider "%s" must implement %s.', is_string($provider) ? $provider : get_debug_type($provider), ServiceProviderInterface::class),
                );
            }

            $providers[] = $provider;
        }

        $routes = $data['routes'] ?? null;

        if ($routes !== null && ! is_string($routes)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "routes" must be a file path string or null.');
        }

        $config = $data['config'] ?? null;

        if ($config !== null && ! is_string($config)) {
            throw ModuleException::invalidManifest($sourceLabel, 'Field "config" must be a file path string or null.');
        }

        return new self(
            name: $name,
            version: $version,
            enabled: $enabled,
            dependencies: array_values(array_unique($dependencies)),
            providers: $providers,
            routes: $routes,
            config: $config,
            basePath: rtrim($basePath, '/'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'version' => $this->version,
            'enabled' => $this->enabled,
            'dependencies' => $this->dependencies,
            'providers' => $this->providers,
            'routes' => $this->routes,
            'config' => $this->config,
            'base_path' => $this->basePath,
        ];
    }
}
