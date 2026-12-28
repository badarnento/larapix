<?php

declare(strict_types=1);

namespace Larapix\Core\Extension;

use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\ContainerInterface;

/**
 * Manages discovery, fail-fast dependency & package validation, runtime scoping,
 * disabled-service guards, state inspection, and deterministic boot ordering for optional extensions.
 */
final class ExtensionManager
{
    private const STATE_VISITING = 1;

    private const STATE_VISITED = 2;

    /** @var array<string, ExtensionInterface> */
    private array $extensions = [];

    /** @var array<string, array<string, mixed>> */
    private array $configs = [];

    /**
     * Enabled extensions in topological boot order, keyed by extension name.
     *
     * @var array<string, ExtensionInterface>
     */
    private array $enabled = [];

    /**
     * Enabled extensions eligible for the current RuntimeMode, keyed by extension name.
     *
     * @var array<string, ExtensionInterface>
     */
    private array $active = [];

    /**
     * @param  list<class-string<ExtensionInterface>|ExtensionInterface>  $definitions
     */
    public function discover(array $definitions, ContainerInterface $container): void
    {
        $this->extensions = [];

        foreach ($definitions as $definition) {
            $extension = is_string($definition)
                ? $container->make($definition)
                : $definition;

            $name = $extension->name();

            if (isset($this->extensions[$name])) {
                throw ExtensionException::duplicateExtension($name);
            }

            $this->extensions[$name] = $extension;
        }
    }

    /**
     * @param  array<string, mixed>  $featuresConfig
     */
    public function validate(array $featuresConfig, RuntimeMode $mode): void
    {
        $this->configs = [];

        /** @var array<string, ExtensionInterface> $candidates */
        $candidates = [];

        foreach ($this->extensions as $name => $extension) {
            $raw = $featuresConfig[$name] ?? [];
            $settings = is_array($raw) ? $raw : [];

            /** @var array<string, mixed> $normalized */
            $normalized = [];
            foreach ($settings as $key => $value) {
                if (is_string($key)) {
                    $normalized[$key] = $value;
                }
            }

            $this->configs[$name] = $normalized;

            if (($normalized['enabled'] ?? false) === true) {
                $candidates[$name] = $extension;
            }
        }

        foreach ($candidates as $name => $extension) {
            $extConfig = $this->configs[$name] ?? [];
            $isActiveInMode = in_array($mode, $extension->supportedRuntimes(), true);

            foreach ($extension->dependencies($extConfig) as $dependency) {
                if (isset($candidates[$dependency])) {
                    if ($isActiveInMode
                        && ! in_array($mode, $candidates[$dependency]->supportedRuntimes(), true)) {
                        throw new ExtensionException(sprintf('Extension "%s" requires "%s", which is inactive in %s mode.', $name, $dependency, $mode->value));
                    }

                    continue;
                }

                if (isset($this->extensions[$dependency])) {
                    throw ExtensionException::disabledDependency($name, $dependency);
                }

                throw ExtensionException::missingDependency($name, $dependency);
            }

            if ($isActiveInMode) {
                foreach ($extension->requiredSymbols($extConfig) as $symbol => $package) {
                    if (! $this->isSymbolAvailable($symbol)) {
                        throw ExtensionException::missingPackage($name, $symbol, $package);
                    }
                }
            }
        }

        ksort($candidates);

        /** @var array<string, int> $state */
        $state = [];
        /** @var list<string> $stack */
        $stack = [];
        /** @var array<string, ExtensionInterface> $ordered */
        $ordered = [];

        foreach (array_keys($candidates) as $name) {
            if (! isset($state[$name])) {
                $this->visit($name, $candidates, $state, $stack, $ordered);
            }
        }

        $this->enabled = $ordered;
        $this->active = array_filter(
            $ordered,
            static fn(ExtensionInterface $ext): bool => in_array($mode, $ext->supportedRuntimes(), true),
        );
    }

    public function register(ApplicationInterface $app, RuntimeMode $mode): void
    {
        $container = $app->container();

        foreach (array_diff_key($this->extensions, $this->active) as $extensionName => $inactive) {
            $message = $this->isEnabled($extensionName)
                ? sprintf('Extension "%s" is enabled but unavailable in %s mode.', $extensionName, $mode->value)
                : null;

            foreach ($inactive->providedServices() as $service) {
                $container->bind($service, static function () use ($extensionName, $message): never {
                    throw new ExtensionNotEnabledException($extensionName, $message);
                });
            }
        }

        foreach ($this->active as $name => $extension) {
            $extension->register(new ExtensionContext(
                application: $app,
                runtimeMode: $mode,
                extensionConfig: $this->configs[$name] ?? [],
            ));
        }
    }

    public function boot(ApplicationInterface $app, RuntimeMode $mode): void
    {
        foreach ($this->active as $name => $extension) {
            $extension->boot(new ExtensionContext(
                application: $app,
                runtimeMode: $mode,
                extensionConfig: $this->configs[$name] ?? [],
            ));
        }
    }

    /**
     * @return list<ExtensionInterface>
     */
    public function all(): array
    {
        return array_values($this->extensions);
    }

    /**
     * @return list<ExtensionInterface>
     */
    public function enabled(): array
    {
        return array_values($this->enabled);
    }

    /**
     * @return list<ExtensionInterface>
     */
    public function active(): array
    {
        return array_values($this->active);
    }

    /**
     * @return list<ExtensionInterface>
     */
    public function disabled(): array
    {
        return array_values(array_filter(
            $this->extensions,
            fn(ExtensionInterface $ext): bool => ! isset($this->enabled[$ext->name()]),
        ));
    }

    public function has(string $name): bool
    {
        return isset($this->extensions[$name]);
    }

    public function isEnabled(string $name): bool
    {
        return isset($this->enabled[$name]);
    }

    public function isActive(string $name): bool
    {
        return isset($this->active[$name]);
    }

    public function get(string $name): ?ExtensionInterface
    {
        return $this->extensions[$name] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function optionsFor(string $name): array
    {
        return $this->configs[$name] ?? [];
    }

    /**
     * @return list<string>
     */
    public function enabledNames(): array
    {
        return array_keys($this->enabled);
    }

    /**
     * @param  array<string, ExtensionInterface>  $candidates
     * @param  array<string, int>  $state
     * @param  list<string>  $stack
     * @param  array<string, ExtensionInterface>  $ordered
     */
    private function visit(
        string $name,
        array $candidates,
        array &$state,
        array &$stack,
        array &$ordered,
    ): void {
        $state[$name] = self::STATE_VISITING;
        $stack[] = $name;

        $dependencies = $candidates[$name]->dependencies($this->configs[$name] ?? []);
        sort($dependencies);

        foreach ($dependencies as $dependency) {
            if (! isset($candidates[$dependency])) {
                continue;
            }

            $depState = $state[$dependency] ?? 0;

            if ($depState === self::STATE_VISITING) {
                $cycleStart = array_search($dependency, $stack, true);
                $cycle = $cycleStart !== false
                    ? array_merge(array_slice($stack, $cycleStart), [$dependency])
                    : [$name, $dependency];

                throw ExtensionException::circularDependency($cycle);
            }

            if ($depState === 0) {
                $this->visit($dependency, $candidates, $state, $stack, $ordered);
            }
        }

        array_pop($stack);
        $state[$name] = self::STATE_VISITED;
        $ordered[$name] = $candidates[$name];
    }

    private function isSymbolAvailable(string $symbol): bool
    {
        foreach (explode('|', $symbol) as $candidate) {
            $trimmed = trim($candidate);

            if ($trimmed === '') {
                continue;
            }

            if (str_starts_with($trimmed, 'ext:')) {
                if (extension_loaded(substr($trimmed, 4))) {
                    return true;
                }

                continue;
            }

            if (class_exists($trimmed) || interface_exists($trimmed)) {
                return true;
            }
        }

        return false;
    }
}
