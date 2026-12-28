<?php

declare(strict_types=1);

namespace Larapix\Core\Services;

use Illuminate\Contracts\Cache\LockProvider;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Contracts\CacheInterface;
use Larapix\Core\Contracts\RateLimiterStoreInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * Single-node cache-backed rate limiter store sharing fixed-window counters across local
 * PHP-FPM or FrankenPHP workers via `CacheInterface` (`file` or `array` store).
 *
 * Uses atomic lock synchronization when backed by a LockProvider (e.g. FileStore) and
 * bounded probabilistic garbage collection for expired FileStore artifacts.
 * For distributed multi-replica rate limiting, use RATE_LIMIT_STORE=redis with FEATURE_REDIS=true.
 */
final class CacheRateLimiterStore implements RateLimiterStoreInterface
{
    private const KEY_PREFIX = 'ratelimit:';

    private const LOCK_PREFIX = 'ratelimit_lock:';

    private const GC_MAX_FILES_PER_SWEEP = 64;

    private int $hitsSinceGc = 0;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly int $lockTimeoutSeconds = 5,
        private readonly int $lockWaitSeconds = 2,
        private readonly int $gcIntervalHits = 100,
    ) {}

    public function hit(string $key, int $decaySeconds): array
    {
        $window = max(1, $decaySeconds);
        $cacheKey = self::KEY_PREFIX . $key;
        $bucket = $this->withLock($key, function () use ($cacheKey, $window): array {
            $now = time();
            $existing = $this->cache->get($cacheKey);

            if (
                ! is_array($existing)
                || ! is_int($existing['attempts'] ?? null)
                || ! is_int($existing['reset_at'] ?? null)
                || $existing['reset_at'] <= $now
            ) {
                $next = [
                    'attempts' => 1,
                    'reset_at' => $now + $window,
                ];

                $this->cache->put($cacheKey, $next, $window);

                return $next;
            }

            $next = [
                'attempts' => $existing['attempts'] + 1,
                'reset_at' => $existing['reset_at'],
            ];

            $remainingTtl = max(1, $next['reset_at'] - $now);
            $this->cache->put($cacheKey, $next, $remainingTtl);

            return $next;
        });

        $this->maybeGarbageCollect();

        return $bucket;
    }

    public function clear(string $key): void
    {
        $this->cache->forget(self::KEY_PREFIX . $key);
    }

    /**
     * Bounded sweep of expired FileStore entries to prevent disk/inode exhaustion.
     */
    public function garbageCollect(int $maxFiles = self::GC_MAX_FILES_PER_SWEEP): int
    {
        if (! $this->cache instanceof CacheManager) {
            return 0;
        }

        $directory = $this->cache->fileStorePath();

        if ($directory === null || ! is_dir($directory)) {
            return 0;
        }

        $now = time();
        $scanned = 0;
        $deleted = 0;

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            /** @var SplFileInfo $item */
            foreach ($iterator as $item) {
                if ($scanned >= $maxFiles) {
                    break;
                }

                $path = $item->getPathname();

                if ($item->isLink()) {
                    continue;
                }

                if ($item->isDir()) {
                    @rmdir($path);

                    continue;
                }

                if ($item->getFilename() === '.gitkeep') {
                    continue;
                }

                $scanned++;
                $handle = @fopen($path, 'rb');

                if ($handle === false) {
                    continue;
                }

                $header = fread($handle, 10);
                fclose($handle);

                if (is_string($header) && strlen($header) === 10 && ctype_digit($header)) {
                    $expiresAt = (int) $header;

                    if ($expiresAt > 0 && $expiresAt <= $now && @unlink($path)) {
                        $deleted++;
                    }
                }
            }
        } catch (Throwable) {
            return $deleted;
        }

        return $deleted;
    }

    /**
     * @param  callable(): array{attempts: int, reset_at: int}  $operation
     * @return array{attempts: int, reset_at: int}
     */
    private function withLock(string $key, callable $operation): array
    {
        if (! $this->cache instanceof CacheManager) {
            throw new ConfigurationException(
                'CacheRateLimiterStore requires a LockProvider-capable CacheManager; refusing to run unlocked rate limiting.',
            );
        }

        $store = $this->cache->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new ConfigurationException(sprintf(
                'Configured cache store "%s" does not implement LockProvider; refusing to run unlocked rate limiting.',
                $store::class,
            ));
        }

        $lock = $store->lock(self::LOCK_PREFIX . $key, max(1, $this->lockTimeoutSeconds));

        if (! $lock->block(max(1, $this->lockWaitSeconds))) {
            throw new RuntimeException('Timed out acquiring rate-limit counter lock.');
        }

        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    private function maybeGarbageCollect(): void
    {
        if ($this->gcIntervalHits <= 0) {
            return;
        }

        $this->hitsSinceGc++;

        if ($this->hitsSinceGc >= $this->gcIntervalHits) {
            $this->hitsSinceGc = 0;
            $this->garbageCollect();
        }
    }
}
