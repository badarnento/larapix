<?php

declare(strict_types=1);

namespace Larapix\Core\Module;

/**
 * Validates module uniqueness and dependencies, then computes a deterministic
 * topological boot order using depth-first search with explicit cycle reporting.
 */
final class ModuleDependencyResolver
{
    private const STATE_VISITING = 1;

    private const STATE_VISITED = 2;

    /**
     * @param  list<ModuleManifest>  $manifests
     * @param  list<string>  $availableCapabilities
     * @return list<ModuleManifest>
     */
    public function resolve(array $manifests, array $availableCapabilities = []): array
    {
        /** @var array<string, ModuleManifest> $indexed */
        $indexed = [];

        foreach ($manifests as $manifest) {
            if (isset($indexed[$manifest->name])) {
                throw ModuleException::duplicateModule($manifest->name);
            }

            $indexed[$manifest->name] = $manifest;
        }

        $capabilities = array_fill_keys($availableCapabilities, true);

        /** @var array<string, ModuleManifest> $enabled */
        $enabled = [];

        foreach ($indexed as $name => $manifest) {
            if ($manifest->enabled) {
                $enabled[$name] = $manifest;
            }
        }

        // Validate dependencies for every enabled module before sorting
        foreach ($enabled as $name => $manifest) {
            foreach ($manifest->dependencies as $dependency) {
                if (isset($enabled[$dependency]) || isset($capabilities[$dependency])) {
                    continue;
                }

                if (isset($indexed[$dependency])) {
                    throw ModuleException::disabledDependency($name, $dependency);
                }

                throw ModuleException::missingDependency($name, $dependency);
            }
        }

        // Deterministic traversal sorted by module name
        ksort($enabled);

        /** @var array<string, int> $state */
        $state = [];
        /** @var list<string> $stack */
        $stack = [];
        /** @var list<ModuleManifest> $resolved */
        $resolved = [];

        foreach ($enabled as $name => $manifest) {
            if (! isset($state[$name])) {
                $this->visit($name, $enabled, $capabilities, $state, $stack, $resolved);
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, ModuleManifest>  $enabled
     * @param  array<string, true>  $capabilities
     * @param  array<string, int>  $state
     * @param  list<string>  $stack
     * @param  list<ModuleManifest>  $resolved
     */
    private function visit(
        string $name,
        array $enabled,
        array $capabilities,
        array &$state,
        array &$stack,
        array &$resolved,
    ): void {
        $state[$name] = self::STATE_VISITING;
        $stack[] = $name;

        $dependencies = $enabled[$name]->dependencies;
        sort($dependencies);

        foreach ($dependencies as $dependency) {
            if (! isset($enabled[$dependency])) {
                if (isset($capabilities[$dependency])) {
                    continue;
                }

                continue;
            }

            $depState = $state[$dependency] ?? 0;

            if ($depState === self::STATE_VISITING) {
                $cycleStart = array_search($dependency, $stack, true);
                $cycle = $cycleStart !== false
                    ? array_merge(array_slice($stack, $cycleStart), [$dependency])
                    : [$name, $dependency];

                throw ModuleException::circularDependency($cycle);
            }

            if ($depState === 0) {
                $this->visit($dependency, $enabled, $capabilities, $state, $stack, $resolved);
            }
        }

        array_pop($stack);
        $state[$name] = self::STATE_VISITED;
        $resolved[] = $enabled[$name];
    }
}
