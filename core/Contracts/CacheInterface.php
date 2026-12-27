<?php

declare(strict_types=1);

namespace Larapix\Core\Contracts;

use Closure;

interface CacheInterface
{
    public function get(string $key, mixed $default = null): mixed;

    public function put(string $key, mixed $value, int $ttlSeconds = 3600): bool;

    public function has(string $key): bool;

    public function forget(string $key): bool;

    public function clear(): bool;

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function remember(string $key, int $ttlSeconds, Closure $callback): mixed;
}
