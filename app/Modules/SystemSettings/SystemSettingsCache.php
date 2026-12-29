<?php

declare(strict_types=1);

namespace App\Modules\SystemSettings;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use JsonException;
use Larapix\Core\Application\Uuid;
use Larapix\Core\Contracts\CacheInterface;
use Larapix\Core\Services\CacheManager;
use Larapix\Extensions\Redis\RedisClientInterface;

/**
 * Worker-safe shared cache for SystemSettings with per-installation prefixing
 * and atomic generation-token invalidation.
 *
 * Stores raw persisted payloads (keeping encrypted values as ciphertext at rest
 * — never caching decrypted plaintext secrets on disk or Redis). Readers capture
 * the generation BEFORE querying the DB and write only to that captured generation;
 * writers atomically advance the generation after the outermost DB commit.
 */
final class SystemSettingsCache
{
    private const VERSION_TTL_SECONDS = 2_592_000;

    private const REDIS_BUMP_LUA = <<<'LUA'
local current = tonumber(redis.call('GET', KEYS[1]) or '1')
local next = current + 1
redis.call('SET', KEYS[1], tostring(next), 'EX', tonumber(ARGV[1]))
return next
LUA;

    private readonly string $prefix;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly ?RedisClientInterface $redis = null,
        private readonly int $ttlSeconds = 300,
        string $prefix = 'larapix_cache',
    ) {
        $sanitized = preg_replace('/[^a-zA-Z0-9_:-]+/', '_', trim($prefix)) ?? 'larapix_cache';
        $this->prefix = $sanitized !== '' ? $sanitized : 'larapix_cache';
    }

    /**
     * @param  Closure(): (array<string, mixed>|null)  $loader
     * @return array<string, mixed>|null
     */
    public function rememberItem(string $group, string $key, Closure $loader): ?array
    {
        $generation = $this->currentVersion();
        $cacheKey = $this->itemKey($generation, $group, $key);
        $cached = $this->read($cacheKey);

        if (is_array($cached) && array_key_exists('exists', $cached)) {
            return is_array($cached['data'] ?? null) ? $cached['data'] : null;
        }

        $value = $loader();
        $this->write($cacheKey, ['exists' => $value !== null, 'data' => $value]);

        return $value;
    }

    /**
     * Advances the shared generation atomically so any overlapping reader loading older
     * DB state writes only into the superseded generation key.
     */
    public function forgetItem(string $group, string $key): void
    {
        $this->invalidateAll();
    }

    public function invalidateAll(): void
    {
        $versionKey = $this->versionKey();

        if ($this->redis !== null) {
            $this->redis->evalScript(self::REDIS_BUMP_LUA, [$versionKey, self::VERSION_TTL_SECONDS], 1);

            return;
        }

        if ($this->cache instanceof CacheManager) {
            $store = $this->cache->store()->getStore();

            if ($store instanceof LockProvider) {
                $store->lock($versionKey . ':lock', 10)->block(10, function () use ($versionKey): void {
                    $next = $this->nextVersionToken($this->readScalar($versionKey));
                    $this->cache->put($versionKey, $next, self::VERSION_TTL_SECONDS);
                });

                return;
            }
        }

        $this->cache->put($versionKey, Uuid::generate(), self::VERSION_TTL_SECONDS);
    }

    public function currentVersion(): string
    {
        $raw = $this->readScalar($this->versionKey());

        return is_string($raw) && $raw !== '' ? $raw : '1';
    }

    private function versionKey(): string
    {
        return $this->prefix . ':settings:version';
    }

    private function itemKey(string $generation, string $group, string $key): string
    {
        return sprintf('%s:settings:v%s:item:%s:%s', $this->prefix, $generation, $group, $key);
    }

    private function nextVersionToken(?string $current): string
    {
        if (is_string($current) && ctype_digit($current)) {
            return (string) (((int) $current) + 1);
        }

        return $current === null || $current === '' ? '2' : Uuid::generate();
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function read(string $key): ?array
    {
        $raw = $this->readScalar($key);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function write(string $key, array $value): void
    {
        try {
            $encoded = json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return;
        }

        $this->writeScalar($key, $encoded, max(1, $this->ttlSeconds));
    }

    private function readScalar(string $key): ?string
    {
        if ($this->redis !== null) {
            return $this->redis->get($key);
        }

        $value = $this->cache->get($key);

        return is_string($value) ? $value : null;
    }

    private function writeScalar(string $key, string $value, int $ttlSeconds): void
    {
        if ($this->redis !== null) {
            $this->redis->set($key, $value, $ttlSeconds);

            return;
        }

        $this->cache->put($key, $value, $ttlSeconds);
    }
}
