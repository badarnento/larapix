<?php

declare(strict_types=1);

namespace Larapix\Extensions\Redis;

use Redis;
use RuntimeException;

/**
 * Lazy PHP ext-redis client wrapper. Opens the TCP connection only on first command.
 */
final class PhpRedisClient implements RedisClientInterface
{
    private ?Redis $client = null;

    public function __construct(
        private readonly string $host = '127.0.0.1',
        private readonly int $port = 6379,
        private readonly ?string $password = null,
        private readonly int $database = 0,
        private readonly float $timeout = 2.0,
    ) {}

    public function get(string $key): ?string
    {
        $value = $this->connect()->get($key);

        return is_string($value) ? $value : null;
    }

    public function set(string $key, string $value, ?int $ttlSeconds = null): bool
    {
        if ($ttlSeconds !== null && $ttlSeconds > 0) {
            return (bool) $this->connect()->setex($key, $ttlSeconds, $value);
        }

        return (bool) $this->connect()->set($key, $value);
    }

    public function delete(string $key): bool
    {
        return (int) $this->connect()->del($key) > 0;
    }

    public function exists(string $key): bool
    {
        return (int) $this->connect()->exists($key) > 0;
    }

    public function ping(): bool
    {
        return $this->connect()->ping() !== false;
    }

    public function disconnect(): void
    {
        if ($this->client !== null) {
            $this->client->close();
            $this->client = null;
        }
    }

    public function isConnected(): bool
    {
        return $this->client !== null;
    }

    private function connect(): Redis
    {
        if ($this->client !== null) {
            return $this->client;
        }

        if (! class_exists(Redis::class)) {
            throw new RuntimeException('PHP ext-redis is not installed.');
        }

        $redis = new Redis();
        $connected = $redis->connect($this->host, $this->port, $this->timeout);

        if (! $connected) {
            throw new RuntimeException(sprintf('Unable to connect to Redis at %s:%d.', $this->host, $this->port));
        }

        if ($this->password !== null && $this->password !== '' && ! $redis->auth($this->password)) {
            $redis->close();

            throw new RuntimeException(sprintf('Redis authentication failed at %s:%d.', $this->host, $this->port));
        }

        if ($this->database > 0 && ! $redis->select($this->database)) {
            $redis->close();

            throw new RuntimeException(sprintf('Unable to select Redis database %d at %s:%d.', $this->database, $this->host, $this->port));
        }

        $this->client = $redis;

        return $this->client;
    }
}
