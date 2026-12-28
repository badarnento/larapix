<?php

declare(strict_types=1);

namespace Larapix\Core\Http\Middleware;

use Larapix\Core\Contracts\RateLimiterStoreInterface;

/**
 * Development/testing process-local rate limiter store.
 *
 * Prunes expired buckets and enforces a hard bucket cap without evicting active
 * security buckets (failing closed when saturated). Not suitable for production
 * multi-worker or multi-replica deployments.
 */
final class InMemoryRateLimiterStore implements RateLimiterStoreInterface
{
    /** @var array<string, array{attempts: int, reset_at: int}> */
    private array $buckets = [];

    public function __construct(
        private readonly int $maxBuckets = 10000,
    ) {}

    public function hit(string $key, int $decaySeconds): array
    {
        $now = time();
        $window = max(1, $decaySeconds);

        if (isset($this->buckets[$key]) && $this->buckets[$key]['reset_at'] > $now) {
            $this->buckets[$key]['attempts']++;

            return $this->buckets[$key];
        }

        if (count($this->buckets) >= max(1, $this->maxBuckets)) {
            $this->pruneExpired($now);

            // Never evict active security buckets (would allow attackers to reset limits); fail closed
            if (! isset($this->buckets[$key]) && count($this->buckets) >= max(1, $this->maxBuckets)) {
                return [
                    'attempts' => PHP_INT_MAX,
                    'reset_at' => $now + $window,
                ];
            }
        }

        $this->buckets[$key] = [
            'attempts' => 1,
            'reset_at' => $now + $window,
        ];

        return $this->buckets[$key];
    }

    public function clear(string $key): void
    {
        unset($this->buckets[$key]);
    }

    public function pruneExpired(?int $now = null): int
    {
        $current = $now ?? time();
        $pruned = 0;

        foreach ($this->buckets as $key => $bucket) {
            if ($bucket['reset_at'] <= $current) {
                unset($this->buckets[$key]);
                $pruned++;
            }
        }

        return $pruned;
    }

    public function count(): int
    {
        return count($this->buckets);
    }
}
