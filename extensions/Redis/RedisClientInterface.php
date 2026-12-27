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

    public function disconnect(): void;
}
