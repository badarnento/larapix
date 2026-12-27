<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

final class ConfigLoader
{
    public function load(string $configPath, ?string $cacheFile = null): ConfigRepository
    {
        if ($cacheFile !== null && is_file($cacheFile) && is_readable($cacheFile)) {
            $cached = require $cacheFile;

            if (! is_array($cached)) {
                throw ConfigurationException::invalidFile($cacheFile);
            }

            /** @var array<string, mixed> $cached */
            return new ConfigRepository($cached);
        }

        if (! is_dir($configPath)) {
            return new ConfigRepository();
        }

        $files = glob(rtrim($configPath, '/') . '/*.php');

        if ($files === false) {
            return new ConfigRepository();
        }

        sort($files);

        /** @var array<string, mixed> $items */
        $items = [];

        foreach ($files as $file) {
            $key = pathinfo($file, PATHINFO_FILENAME);
            $data = require $file;

            if (! is_array($data)) {
                throw ConfigurationException::invalidFile($file);
            }

            $items[$key] = $data;
        }

        return new ConfigRepository($items);
    }
}
