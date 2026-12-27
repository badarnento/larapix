<?php

declare(strict_types=1);

namespace Larapix\Core\Module;

use JsonException;

/**
 * Discovers internal and external modules deterministically.
 *
 * Resolution order:
 * 1. Compiled PHP cache manifest (zero filesystem scanning in production).
 * 2. Explicit manifest entries from bootstrap/modules.php.
 * 3. Optional directory auto-discovery and Composer extra.larapix.modules entries.
 */
final class ModuleDiscovery
{
    /**
     * @param  list<string|ModuleManifest>  $explicitEntries
     * @param  list<string>  $scanDirectories
     * @return list<ModuleManifest>
     */
    public function discover(
        array $explicitEntries = [],
        ?string $cacheFile = null,
        array $scanDirectories = [],
        ?string $composerInstalledJson = null,
    ): array {
        if ($cacheFile !== null && is_file($cacheFile) && is_readable($cacheFile)) {
            return $this->loadFromCache($cacheFile);
        }

        /** @var list<ModuleManifest> $manifests */
        $manifests = [];
        /** @var array<string, true> $loadedPaths */
        $loadedPaths = [];

        foreach ($explicitEntries as $entry) {
            if ($entry instanceof ModuleManifest) {
                $manifests[] = $entry;

                continue;
            }

            $canonical = $this->canonicalPath($entry);

            if (isset($loadedPaths[$canonical])) {
                continue;
            }

            $loadedPaths[$canonical] = true;
            $manifests[] = $this->loadManifestFile($entry);
        }

        foreach ($scanDirectories as $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            $files = glob(rtrim($directory, '/') . '/*/module.php');

            if ($files === false) {
                continue;
            }

            sort($files);

            foreach ($files as $file) {
                $canonical = $this->canonicalPath($file);

                if (isset($loadedPaths[$canonical])) {
                    continue;
                }

                $loadedPaths[$canonical] = true;
                $manifests[] = $this->loadManifestFile($file);
            }
        }

        if ($composerInstalledJson !== null && is_file($composerInstalledJson) && is_readable($composerInstalledJson)) {
            foreach ($this->discoverComposerManifestPaths($composerInstalledJson) as $file) {
                $canonical = $this->canonicalPath($file);

                if (isset($loadedPaths[$canonical])) {
                    continue;
                }

                $loadedPaths[$canonical] = true;
                $manifests[] = $this->loadManifestFile($file);
            }
        }

        return $manifests;
    }

    /**
     * @param  list<ModuleManifest>  $manifests
     */
    public function compileCache(string $cacheFile, array $manifests): void
    {
        $directory = dirname($cacheFile);

        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $exported = array_map(
            static fn(ModuleManifest $manifest): array => $manifest->toArray(),
            $manifests,
        );

        $content = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($exported, true) . ";\n";
        $tempFile = $cacheFile . '.tmp.' . bin2hex(random_bytes(4));

        file_put_contents($tempFile, $content, LOCK_EX);
        rename($tempFile, $cacheFile);
    }

    /**
     * @return list<ModuleManifest>
     */
    private function loadFromCache(string $cacheFile): array
    {
        $cached = require $cacheFile;

        if (! is_array($cached)) {
            throw ModuleException::invalidManifest($cacheFile, 'Compiled module cache must return an array.');
        }

        $manifests = [];

        foreach ($cached as $entry) {
            if (! is_array($entry)) {
                throw ModuleException::invalidManifest($cacheFile, 'Each cached module entry must be an array.');
            }

            $basePath = is_string($entry['base_path'] ?? null) ? $entry['base_path'] : dirname($cacheFile);
            $manifests[] = ModuleManifest::fromArray($entry, $basePath, $cacheFile);
        }

        return $manifests;
    }

    private function loadManifestFile(string $path): ModuleManifest
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw ModuleException::invalidManifest($path, 'Manifest file does not exist or is not readable.');
        }

        $data = require $path;

        if (! is_array($data)) {
            throw ModuleException::invalidManifest($path, 'Manifest file must return an array.');
        }

        return ModuleManifest::fromArray($data, dirname($path), $path);
    }

    /**
     * Parses vendor/composer/installed.json for external packages declaring extra.larapix.modules.
     *
     * @return list<string>
     */
    private function discoverComposerManifestPaths(string $installedJsonPath): array
    {
        $raw = file_get_contents($installedJsonPath);

        if ($raw === false) {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (! is_array($decoded)) {
            return [];
        }

        $packages = isset($decoded['packages']) && is_array($decoded['packages'])
            ? $decoded['packages']
            : $decoded;

        $composerDir = dirname($installedJsonPath);
        $paths = [];

        foreach ($packages as $package) {
            if (! is_array($package)) {
                continue;
            }

            $extra = $package['extra'] ?? null;

            if (! is_array($extra) || ! isset($extra['larapix']) || ! is_array($extra['larapix'])) {
                continue;
            }

            $moduleEntries = $extra['larapix']['modules'] ?? null;

            if (! is_array($moduleEntries)) {
                continue;
            }

            $installPath = is_string($package['install-path'] ?? null)
                ? $composerDir . '/' . $package['install-path']
                : null;

            if ($installPath === null) {
                continue;
            }

            foreach ($moduleEntries as $relativeManifest) {
                if (! is_string($relativeManifest) || trim($relativeManifest) === '') {
                    continue;
                }

                $paths[] = rtrim($installPath, '/') . '/' . ltrim($relativeManifest, '/');
            }
        }

        sort($paths);

        return $paths;
    }

    private function canonicalPath(string $path): string
    {
        $real = realpath($path);

        return $real !== false ? $real : $path;
    }
}
