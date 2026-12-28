<?php

declare(strict_types=1);

namespace Larapix\Extensions\Filesystem;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Hardened local filesystem storage driver.
 *
 * Enforces canonical storage-root containment, rejects symlinks in every existing
 * path component, verifies existing ancestors with realpath(), creates directories
 * race-safely, and writes atomically via same-directory temp file + rename().
 * Note: PHP-level path checks significantly reduce escape risk but cannot guarantee
 * complete kernel-level TOCTOU immunity if untrusted processes share write access.
 */
final class LocalStorageDriver implements StorageInterface
{
    private readonly string $root;

    public function __construct(string $root)
    {
        if (trim($root) === '' || str_contains($root, "\0")) {
            throw new InvalidArgumentException('Storage root path must be a valid non-empty path.');
        }

        if (is_link($root)) {
            throw new InvalidArgumentException('Storage root path must not be a symbolic link.');
        }

        if (! is_dir($root) && ! @mkdir($root, 0750, true) && ! is_dir($root)) {
            throw new RuntimeException(sprintf('Unable to initialize storage root directory "%s".', $root));
        }

        $real = realpath($root);

        if ($real === false || ! is_dir($real)) {
            throw new RuntimeException(sprintf('Unable to resolve canonical storage root "%s".', $root));
        }

        $this->root = rtrim($real, DIRECTORY_SEPARATOR);
    }

    public function put(string $path, string $contents): bool
    {
        $fullPath = $this->resolveSafePath($path);
        $dir = dirname($fullPath);

        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new RuntimeException(sprintf('Unable to create storage directory "%s".', $dir));
        }

        // Re-validate parent directory after creation to ensure canonical containment
        $realDir = realpath($dir);

        if ($realDir === false || ($realDir !== $this->root && ! str_starts_with($realDir, $this->root . DIRECTORY_SEPARATOR))) {
            throw new InvalidArgumentException(sprintf('Storage destination escapes root directory: "%s".', $path));
        }

        $temp = $realDir . DIRECTORY_SEPARATOR . '.tmp.' . bin2hex(random_bytes(8));
        $handle = @fopen($temp, 'xb');

        if ($handle === false) {
            return false;
        }

        $writtenOk = false;

        try {
            if (! @chmod($temp, 0640)) {
                return false;
            }

            $bytes = fwrite($handle, $contents);

            if ($bytes === false || $bytes !== strlen($contents) || ! fflush($handle)) {
                return false;
            }

            $writtenOk = true;
        } catch (Throwable) {
            $writtenOk = false;
        } finally {
            fclose($handle);

            if (! $writtenOk) {
                @unlink($temp);
            }
        }

        if (! $writtenOk) {
            return false;
        }

        if (is_link($fullPath)) {
            @unlink($temp);

            throw new InvalidArgumentException(sprintf('Symbolic links are not allowed in storage paths: "%s".', $path));
        }

        if (! @rename($temp, $fullPath)) {
            @unlink($temp);

            return false;
        }

        return true;
    }

    public function get(string $path): ?string
    {
        $fullPath = $this->resolveSafePath($path);

        if (is_link($fullPath) || ! is_file($fullPath) || ! is_readable($fullPath)) {
            return null;
        }

        $contents = file_get_contents($fullPath);

        return $contents !== false ? $contents : null;
    }

    public function exists(string $path): bool
    {
        $fullPath = $this->resolveSafePath($path);

        return ! is_link($fullPath) && is_file($fullPath);
    }

    public function delete(string $path): bool
    {
        $fullPath = $this->resolveSafePath($path);

        if (is_link($fullPath) || ! is_file($fullPath)) {
            return false;
        }

        return unlink($fullPath);
    }

    public function files(string $directory = ''): array
    {
        $target = $directory === '' ? $this->root : $this->resolveSafePath($directory);

        if (is_link($target) || ! is_dir($target)) {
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

            $candidate = $target . DIRECTORY_SEPARATOR . $item;

            if (! is_link($candidate) && is_file($candidate)) {
                $prefix = $directory !== '' ? trim(str_replace('\\', '/', $directory), '/') . '/' : '';
                $result[] = $prefix . $item;
            }
        }

        sort($result);

        return $result;
    }

    private function resolveSafePath(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new InvalidArgumentException('Storage path must not contain null bytes.');
        }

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

        // Walk every existing path component to reject symlinks and verify canonical containment
        $current = $this->root;

        foreach ($segments as $segment) {
            $current .= DIRECTORY_SEPARATOR . $segment;

            if (is_link($current)) {
                throw new InvalidArgumentException(sprintf('Symbolic links are not allowed in storage paths: "%s".', $path));
            }

            if (file_exists($current)) {
                $resolved = realpath($current);

                if ($resolved === false || ! str_starts_with($resolved, $this->root . DIRECTORY_SEPARATOR)) {
                    throw new InvalidArgumentException(sprintf('Storage path escapes root directory: "%s".', $path));
                }
            }
        }

        return $current;
    }
}
