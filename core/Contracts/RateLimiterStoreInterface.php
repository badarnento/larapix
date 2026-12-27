<?php

declare(strict_types=1);

namespace Larapix\Core\Contracts;

interface RateLimiterStoreInterface
{
    /**
     * Increments the counter for the given key within the decay window.
     *
     * @return array{attempts: int, reset_at: int}
     */
    public function hit(string $key, int $decaySeconds): array;

    public function clear(string $key): void;
}
