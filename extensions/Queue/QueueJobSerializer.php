<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

use InvalidArgumentException;
use JsonException;
use Larapix\Core\Contracts\ContainerInterface;
use RuntimeException;

/**
 * Strict JSON-only serializer for persistent queue jobs.
 * Never calls PHP unserialize(); validates target classes implement SerializableJobInterface.
 */
final class QueueJobSerializer
{
    private const BEARER_PATTERN = '/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i';

    public function encode(JobInterface $job): string
    {
        if (! $job instanceof SerializableJobInterface) {
            throw new InvalidArgumentException(sprintf(
                'Job %s must implement %s to be dispatched on persistent queue drivers (database, redis).',
                $job::class,
                SerializableJobInterface::class,
            ));
        }

        try {
            return json_encode([
                'job' => $job::class,
                'payload' => $job->toPayload(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException(
                sprintf('Unable to JSON-encode payload for job %s: %s', $job::class, $exception->getMessage()),
                0,
                $exception,
            );
        }
    }

    /**
     * @return array{job_class: string, job: SerializableJobInterface}
     */
    public function decode(string $json, ContainerInterface $container): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Corrupt queue job JSON payload: ' . $exception->getMessage(), 0, $exception);
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('Queue job payload must decode to a JSON object.');
        }

        $jobClass = $decoded['job'] ?? null;
        $payload = $decoded['payload'] ?? null;

        if (! is_string($jobClass) || $jobClass === '') {
            throw new RuntimeException('Queue job payload is missing a valid "job" class name.');
        }

        if (! class_exists($jobClass) || ! is_subclass_of($jobClass, SerializableJobInterface::class)) {
            throw new RuntimeException(sprintf(
                'Queue job class "%s" does not exist or does not implement %s.',
                $jobClass,
                SerializableJobInterface::class,
            ));
        }

        if (! is_array($payload)) {
            throw new RuntimeException(sprintf('Queue job "%s" payload must be a JSON object/array.', $jobClass));
        }

        /** @var array<string, mixed> $payload */
        /** @var class-string<SerializableJobInterface> $jobClass */
        $instance = $jobClass::fromPayload($payload, $container);

        return [
            'job_class' => $jobClass,
            'job' => $instance,
        ];
    }

    public function extractJobClass(string $json): string
    {
        $decoded = json_decode($json, true);

        if (is_array($decoded) && is_string($decoded['job'] ?? null) && $decoded['job'] !== '') {
            return mb_substr($decoded['job'], 0, 255);
        }

        return 'unknown';
    }

    public function sanitizeError(string $message): string
    {
        $cleaned = preg_replace(self::BEARER_PATTERN, 'Bearer [REDACTED]', $message) ?? $message;
        $normalized = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $cleaned) ?? $cleaned);

        return mb_substr($normalized, 0, 1000);
    }
}
