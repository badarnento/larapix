<?php

declare(strict_types=1);

namespace Larapix\Core\Http\Middleware;

use Larapix\Core\Contracts\RateLimiterStoreInterface;

final class InMemoryRateLimiterStore implements RateLimiterStoreInterface
{
    /** @var array<string, array{attempts: int, reset_at: int}> */
    private array $buckets = [];

    public function hit(string $key, int $decaySeconds): array
    {
        $now = time();
        $window = max(1, $decaySeconds);

        if (! isset($this->buckets[$key]) || $this->buckets[$key]['reset_at'] <= $now) {
            $this->buckets[$key] = [
                'attempts' => 1,
                'reset_at' => $now + $window,
            ];

            return $this->buckets[$key];
        }

        $this->buckets[$key]['attempts']++;

        return $this->buckets[$key];
    }

    public function clear(string $key): void
    {
        unset($this->buckets[$key]);
    }
}
