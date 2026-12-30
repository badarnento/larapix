<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

use JsonException;
use Larapix\Core\Application\Uuid;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Extensions\Redis\RedisClientInterface;
use Throwable;

/**
 * Redis-backed persistent queue driver using atomic Lua list operations via
 * RedisClientInterface::evalScript() and per-installation CACHE_PREFIX namespacing.
 *
 * Uses strict JSON-only payloads (SerializableJobInterface) — never PHP unserialize().
 */
final class RedisQueueDriver implements PersistentQueueDriverInterface
{
    private const LUA_PUSH = <<<'LUA'
return redis.call('RPUSH', KEYS[1], ARGV[1])
LUA;

    private const LUA_POP = <<<'LUA'
return redis.call('LPOP', KEYS[1])
LUA;

    private const LUA_LEN = <<<'LUA'
return redis.call('LLEN', KEYS[1])
LUA;

    private const LUA_LIST_RANGE = <<<'LUA'
return redis.call('LRANGE', KEYS[1], 0, tonumber(ARGV[1]) - 1)
LUA;

    private const LUA_RETRY_FAILED = <<<'LUA'
local failedKey = KEYS[1]
local pendingKey = KEYS[2]
local targetId = ARGV[1]
local items = redis.call('LRANGE', failedKey, 0, -1)
local kept = {}
local retried = 0
for _, raw in ipairs(items) do
  local ok, decoded = pcall(cjson.decode, raw)
  if ok and type(decoded) == 'table' and (targetId == '' or tostring(decoded.id) == targetId) then
    local envelope = cjson.encode({
      id = decoded.id,
      job_class = decoded.job_class,
      payload = decoded.payload,
      attempts = 0,
      max_attempts = decoded.max_attempts or 3
    })
    redis.call('RPUSH', pendingKey, envelope)
    retried = retried + 1
  else
    table.insert(kept, raw)
  end
end
redis.call('DEL', failedKey)
for _, raw in ipairs(kept) do
  redis.call('RPUSH', failedKey, raw)
end
return retried
LUA;

    private readonly string $prefix;

    public function __construct(
        private readonly RedisClientInterface $redis,
        private readonly ContainerInterface $container,
        private readonly QueueJobSerializer $serializer = new QueueJobSerializer(),
        private readonly int $maxAttempts = 3,
        string $prefix = 'larapix_cache',
    ) {
        $sanitized = preg_replace('/[^a-zA-Z0-9_:-]+/', '_', trim($prefix)) ?? 'larapix_cache';
        $this->prefix = $sanitized !== '' ? $sanitized : 'larapix_cache';
    }

    public function dispatch(JobInterface $job, string $queue = 'default'): void
    {
        $payloadJson = $this->serializer->encode($job);
        $envelope = json_encode([
            'id' => Uuid::generate(),
            'job_class' => $job::class,
            'payload' => $payloadJson,
            'attempts' => 0,
            'max_attempts' => max(1, $this->maxAttempts),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->redis->evalScript(self::LUA_PUSH, [$this->pendingKey($queue), $envelope], 1);
    }

    public function pop(string $queue = 'default'): ?JobInterface
    {
        $claimed = $this->claim($queue);

        if ($claimed === null) {
            return null;
        }

        if ($claimed->deserializationError !== null) {
            $this->fail($claimed, $claimed->deserializationError);

            return null;
        }

        return $claimed->job;
    }

    public function size(string $queue = 'default'): int
    {
        $result = $this->redis->evalScript(self::LUA_LEN, [$this->pendingKey($queue)], 1);

        return is_numeric($result) ? (int) $result : 0;
    }

    public function claim(string $queue = 'default', ?string $workerId = null, ?int $nowTimestamp = null): ?ClaimedJob
    {
        $normalizedQueue = $this->normalizeQueue($queue);
        $raw = $this->redis->evalScript(self::LUA_POP, [$this->pendingKey($normalizedQueue)], 1);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $id = Uuid::generate();
        $jobClass = 'unknown';
        $payloadJson = $raw;
        $attempts = 1;
        $maxAttempts = max(1, $this->maxAttempts);
        $job = null;
        $deserializationError = null;

        try {
            $envelope = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($envelope) || ! is_string($envelope['payload'] ?? null)) {
                throw new JsonException('Invalid Redis queue envelope.');
            }

            $id = is_string($envelope['id'] ?? null) && $envelope['id'] !== '' ? $envelope['id'] : $id;
            $payloadJson = $envelope['payload'];
            $attempts = (is_numeric($envelope['attempts'] ?? null) ? (int) $envelope['attempts'] : 0) + 1;
            $maxAttempts = max(1, is_numeric($envelope['max_attempts'] ?? null) ? (int) $envelope['max_attempts'] : $this->maxAttempts);
            $jobClass = is_string($envelope['job_class'] ?? null) && $envelope['job_class'] !== ''
                ? $envelope['job_class']
                : $this->serializer->extractJobClass($payloadJson);

            $decoded = $this->serializer->decode($payloadJson, $this->container);
            $jobClass = $decoded['job_class'];
            $job = $decoded['job'];
        } catch (Throwable $exception) {
            $deserializationError = $exception;
        }

        return new ClaimedJob(
            id: $id,
            queue: $normalizedQueue,
            jobClass: $jobClass,
            payloadJson: $payloadJson,
            attempts: $attempts,
            maxAttempts: $maxAttempts,
            job: $job,
            deserializationError: $deserializationError,
        );
    }

    public function ack(ClaimedJob $claimed): void
    {
        // Already removed atomically on LPOP
    }

    public function fail(ClaimedJob $claimed, Throwable $exception, ?int $nowTimestamp = null): string
    {
        $now = $nowTimestamp ?? time();
        $safeError = $this->serializer->sanitizeError($exception->getMessage());

        if ($claimed->attempts < $claimed->maxAttempts) {
            $envelope = json_encode([
                'id' => $claimed->id,
                'job_class' => $claimed->jobClass,
                'payload' => $claimed->payloadJson,
                'attempts' => $claimed->attempts,
                'max_attempts' => $claimed->maxAttempts,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $this->redis->evalScript(self::LUA_PUSH, [$this->pendingKey($claimed->queue), $envelope], 1);

            return 'retried';
        }

        $failedEntry = json_encode([
            'id' => $claimed->id,
            'queue' => $claimed->queue,
            'job_class' => $claimed->jobClass,
            'payload' => $claimed->payloadJson,
            'max_attempts' => $claimed->maxAttempts,
            'error' => $safeError,
            'failed_at' => gmdate('Y-m-d H:i:s', $now),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->redis->evalScript(self::LUA_PUSH, [$this->failedKey($claimed->queue), $failedEntry], 1);

        return 'failed';
    }

    public function listFailed(?string $queue = null, int $limit = 50): array
    {
        $targetQueue = $queue !== null && trim($queue) !== '' ? $this->normalizeQueue($queue) : 'default';
        $rawList = $this->redis->evalScript(
            self::LUA_LIST_RANGE,
            [$this->failedKey($targetQueue), max(1, min(500, $limit))],
            1,
        );

        if (! is_array($rawList)) {
            return [];
        }

        $result = [];

        foreach ($rawList as $raw) {
            if (! is_string($raw)) {
                continue;
            }

            $decoded = json_decode($raw, true);

            if (! is_array($decoded)) {
                continue;
            }

            $result[] = [
                'id' => is_string($decoded['id'] ?? null) ? $decoded['id'] : '',
                'queue' => is_string($decoded['queue'] ?? null) ? $decoded['queue'] : $targetQueue,
                'job_class' => is_string($decoded['job_class'] ?? null) ? $decoded['job_class'] : 'unknown',
                'error' => is_string($decoded['error'] ?? null) ? $decoded['error'] : '',
                'failed_at' => is_string($decoded['failed_at'] ?? null) ? $decoded['failed_at'] : '',
            ];
        }

        return $result;
    }

    public function retryFailed(?string $id = null, ?string $queue = null): int
    {
        $targetQueue = $queue !== null && trim($queue) !== '' ? $this->normalizeQueue($queue) : 'default';
        $targetId = $id !== null ? trim($id) : '';

        $count = $this->redis->evalScript(
            self::LUA_RETRY_FAILED,
            [$this->failedKey($targetQueue), $this->pendingKey($targetQueue), $targetId],
            2,
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    private function pendingKey(string $queue): string
    {
        return sprintf('%s:queue:%s:pending', $this->prefix, $this->normalizeQueue($queue));
    }

    private function failedKey(string $queue): string
    {
        return sprintf('%s:queue:%s:failed', $this->prefix, $this->normalizeQueue($queue));
    }

    private function normalizeQueue(string $queue): string
    {
        $trimmed = trim($queue);

        return $trimmed !== '' ? mb_substr($trimmed, 0, 64) : 'default';
    }
}
