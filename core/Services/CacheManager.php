<?php

declare(strict_types=1);

namespace Larapix\Core\Services;

use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Filesystem\Filesystem;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Contracts\CacheInterface;
use Larapix\Core\Contracts\ConfigInterface;

/**
 * Lazy cache adapter powered by illuminate/cache (file and array stores out of the box).
 */
final class CacheManager implements CacheInterface
{
    /** @var array<string, Repository> */
    private array $repositories = [];

    public function __construct(
        private readonly ConfigInterface $config,
        private readonly string $basePath,
    ) {}

    public function store(?string $name = null): Repository
    {
        $storeName = $name ?? $this->config->string('cache.default', 'file');

        if (isset($this->repositories[$storeName])) {
            return $this->repositories[$storeName];
        }

        $stores = $this->config->array('cache.stores', []);
        $storeConfig = $stores[$storeName] ?? null;

        if (! is_array($storeConfig)) {
            throw new ConfigurationException(sprintf(
                'Cache store "%s" is not configured in config/cache.php.',
                $storeName,
            ));
        }

        $driver = is_string($storeConfig['driver'] ?? null) ? $storeConfig['driver'] : '';

        $store = match ($driver) {
            'array' => new ArrayStore(),
            'file' => $this->createFileStore($storeConfig),
            default => throw new ConfigurationException(sprintf(
                'Unsupported cache driver "%s" for store "%s".',
                $driver,
                $storeName,
            )),
        };

        $this->repositories[$storeName] = new Repository($store);

        return $this->repositories[$storeName];
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->store()->get($key, $default);
    }

    public function put(string $key, mixed $value, int $ttlSeconds = 3600): bool
    {
        return $this->store()->put($key, $value, max(1, $ttlSeconds));
    }

    public function has(string $key): bool
    {
        return $this->store()->has($key);
    }

    public function forget(string $key): bool
    {
        return $this->store()->forget($key);
    }

    public function clear(): bool
    {
        return $this->store()->clear();
    }

    public function remember(string $key, int $ttlSeconds, Closure $callback): mixed
    {
        return $this->store()->remember($key, max(1, $ttlSeconds), $callback);
    }

    /**
     * @param  array<array-key, mixed>  $storeConfig
     */
    private function createFileStore(array $storeConfig): FileStore
    {
        $rawPath = is_string($storeConfig['path'] ?? null) ? $storeConfig['path'] : 'storage/cache';
        $path = str_starts_with($rawPath, '/')
            ? $rawPath
            : rtrim($this->basePath, '/') . '/' . ltrim($rawPath, '/');

        if (! is_dir($path)) {
            mkdir($path, 0775, true);
        }

        return new FileStore(new Filesystem(), $path);
    }
}
