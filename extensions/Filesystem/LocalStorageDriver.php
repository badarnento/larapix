<?php

declare(strict_types=1);

namespace Larapix\Extensions\Filesystem;

use InvalidArgumentException;

/**
 * Path-traversal-hardened local filesystem storage driver.
 */
final class LocalStorageDriver implements StorageInterface
{
    private readonly string $root;

    public function __construct(string $root)
    {
        if (! is_dir($root)) {
            mkdir($root, 0775, true);
        }

        $real = realpath($root);
        $this->root = rtrim($real !== false ? $real : $root, '/');
    }

    public function put(string $path, string $contents): bool
    {
        $fullPath = $this->resolveSafePath($path);
        $dir = dirname($fullPath);

        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return file_put_contents($fullPath, $contents, LOCK_EX) !== false;
    }

    public function get(string $path): ?string
    {
        $fullPath = $this->resolveSafePath($path);

        if (! is_file($fullPath) || ! is_readable($fullPath)) {
            return null;
        }

        $contents = file_get_contents($fullPath);

        return $contents !== false ? $contents : null;
    }

    public function exists(string $path): bool
    {
        return is_file($this->resolveSafePath($path));
    }

    public function delete(string $path): bool
    {
        $fullPath = $this->resolveSafePath($path);

        if (! is_file($fullPath)) {
            return false;
        }

        return unlink($fullPath);
    }

    public function files(string $directory = ''): array
    {
        $target = $directory === '' ? $this->root : $this->resolveSafePath($directory);

        if (! is_dir($target)) {
            return [];
        }

        $items = scandir($target);

        if ($items === false) {
            return [];
        }

        $result = [];

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $candidate = $target . '/' . $item;

            if (is_file($candidate)) {
                $prefix = $directory !== '' ? trim($directory, '/') . '/' : '';
                $result[] = $prefix . $item;
            }
        }

        sort($result);

        return $result;
    }

    private function resolveSafePath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $segments = [];

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new InvalidArgumentException(sprintf('Path traversal is not allowed: "%s".', $path));
            }

            $segments[] = $segment;
        }

        if ($segments === []) {
            throw new InvalidArgumentException('Storage path must not be empty.');
        }

        return $this->root . '/' . implode('/', $segments);
    }
}
