<?php

declare(strict_types=1);

namespace Larapix\Extensions\Redis;

use Redis;
use RedisException;
use RuntimeException;

/**
 * Lazy PHP ext-redis client wrapper. Opens the TCP connection only on first command,
 * configures bounded read timeouts, resets broken sockets so persistent workers are
 * never permanently poisoned, and retries ONLY strictly idempotent read operations.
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
        private readonly float $readTimeout = 2.0,
    ) {}

    public function get(string $key): ?string
    {
        $value = $this->runIdempotentRead(static fn(Redis $redis): mixed => $redis->get($key));

        return is_string($value) ? $value : null;
    }

    public function set(string $key, string $value, ?int $ttlSeconds = null): bool
    {
        return $this->runNonIdempotent(static function (Redis $redis) use ($key, $value, $ttlSeconds): bool {
            if ($ttlSeconds !== null && $ttlSeconds > 0) {
                return (bool) $redis->setex($key, $ttlSeconds, $value);
            }

            return (bool) $redis->set($key, $value);
        });
    }

    public function delete(string $key): bool
    {
        return $this->runNonIdempotent(static fn(Redis $redis): bool => (int) $redis->del($key) > 0);
    }

    public function exists(string $key): bool
    {
        return $this->runIdempotentRead(static fn(Redis $redis): bool => (int) $redis->exists($key) > 0);
    }

    public function ping(): bool
    {
        return $this->runIdempotentRead(static fn(Redis $redis): bool => $redis->ping() !== false);
    }

    public function evalScript(string $script, array $args = [], int $numKeys = 0): mixed
    {
        // Never blindly retry Lua scripts after an uncertain connection failure
        return $this->runNonIdempotent(static fn(Redis $redis): mixed => $redis->eval($script, $args, $numKeys));
    }

    public function disconnect(): void
    {
        if ($this->client !== null) {
            try {
                $this->client->close();
            } catch (RedisException) {
                // Ignore close failures on already-broken sockets
            }
            $this->client = null;
        }
    }

    public function isConnected(): bool
    {
        return $this->client !== null;
    }

    /**
     * @template TReturn
     *
     * @param  callable(Redis): TReturn  $operation
     * @return TReturn
     */
    private function runIdempotentRead(callable $operation): mixed
    {
        try {
            return $operation($this->connect());
        } catch (RedisException) {
            $this->disconnect();

            return $operation($this->connect());
        }
    }

    /**
     * Executes a mutating/uncertain operation without blind retry, resetting the socket
     * on RedisException so subsequent worker requests can reconnect cleanly.
     *
     * @template TReturn
     *
     * @param  callable(Redis): TReturn  $operation
     * @return TReturn
     */
    private function runNonIdempotent(callable $operation): mixed
    {
        try {
            return $operation($this->connect());
        } catch (RedisException $exception) {
            $this->disconnect();

            throw new RuntimeException('Redis operation failed: ' . $exception->getMessage(), 0, $exception);
        }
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

        $redis->setOption(Redis::OPT_READ_TIMEOUT, $this->readTimeout);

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
