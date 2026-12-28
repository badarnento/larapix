<?php

declare(strict_types=1);

namespace Larapix\Extensions\Redis;

use Larapix\Core\Contracts\RateLimiterStoreInterface;
use RuntimeException;

/**
 * Distributed multi-replica rate limiter store backed by an atomic Redis Lua script.
 * Executes INCR + conditional EXPIRE + TTL lookup in a single server-side roundtrip.
 */
final class RedisRateLimiterStore implements RateLimiterStoreInterface
{
    private const KEY_PREFIX = 'larapix:ratelimit:';

    private const HIT_LUA_SCRIPT = <<<'LUA'
local current = redis.call('INCR', KEYS[1])
if current == 1 then
    redis.call('EXPIRE', KEYS[1], tonumber(ARGV[1]))
end
local ttl = redis.call('TTL', KEYS[1])
if ttl < 0 then
    redis.call('EXPIRE', KEYS[1], tonumber(ARGV[1]))
    ttl = tonumber(ARGV[1])
end
return {current, ttl}
LUA;

    public function __construct(
        private readonly RedisClientInterface $redis,
    ) {}

    public function hit(string $key, int $decaySeconds): array
    {
        $window = max(1, $decaySeconds);
        $result = $this->redis->evalScript(
            self::HIT_LUA_SCRIPT,
            [self::KEY_PREFIX . $key, $window],
            1,
        );

        if (! is_array($result) || ! isset($result[0], $result[1]) || ! is_numeric($result[0]) || ! is_numeric($result[1])) {
            throw new RuntimeException('Unexpected response from Redis atomic rate-limiter script.');
        }

        return [
            'attempts' => max(1, (int) $result[0]),
            'reset_at' => time() + max(1, (int) $result[1]),
        ];
    }

    public function clear(string $key): void
    {
        $this->redis->delete(self::KEY_PREFIX . $key);
    }
}
