<?php

declare(strict_types=1);

namespace Larapix\Extensions\Redis;

interface RedisClientInterface
{
    public function get(string $key): ?string;

    public function set(string $key, string $value, ?int $ttlSeconds = null): bool;

    public function delete(string $key): bool;

    public function exists(string $key): bool;

    public function ping(): bool;

    /**
     * Executes an atomic server-side Lua script via Redis EVAL.
     *
     * @param  list<int|string>  $args
     */
    public function evalScript(string $script, array $args = [], int $numKeys = 0): mixed;

    public function disconnect(): void;
}
