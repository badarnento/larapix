<?php

declare(strict_types=1);

namespace Larapix\Core\Services;

use Larapix\Core\Contracts\CacheInterface;
use Larapix\Core\Contracts\RateLimiterStoreInterface;

/**
 * Cache-backed rate limiter store sharing fixed-window counters across local
 * PHP-FPM or FrankenPHP worker processes via `CacheInterface` (`file` or `array` store).
 *
 * Note: Uses best-effort get()/put() semantics. For strict multi-replica limits across
 * distributed nodes, enforce rate limiting at the ingress/proxy or bind a custom atomic
 * Redis RateLimiterStoreInterface implementation.
 */
final class CacheRateLimiterStore implements RateLimiterStoreInterface
{
    private const KEY_PREFIX = 'ratelimit:';

    public function __construct(
        private readonly CacheInterface $cache,
    ) {}

    public function hit(string $key, int $decaySeconds): array
    {
        $now = time();
        $window = max(1, $decaySeconds);
        $cacheKey = self::KEY_PREFIX . $key;

        $existing = $this->cache->get($cacheKey);

        if (
            ! is_array($existing)
            || ! is_int($existing['attempts'] ?? null)
            || ! is_int($existing['reset_at'] ?? null)
            || $existing['reset_at'] <= $now
        ) {
            $bucket = [
                'attempts' => 1,
                'reset_at' => $now + $window,
            ];

            $this->cache->put($cacheKey, $bucket, $window);

            return $bucket;
        }

        $bucket = [
            'attempts' => $existing['attempts'] + 1,
            'reset_at' => $existing['reset_at'],
        ];

        $remainingTtl = max(1, $bucket['reset_at'] - $now);
        $this->cache->put($cacheKey, $bucket, $remainingTtl);

        return $bucket;
    }

    public function clear(string $key): void
    {
        $this->cache->forget(self::KEY_PREFIX . $key);
    }
}
