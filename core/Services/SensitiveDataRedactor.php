<?php

declare(strict_types=1);

namespace Larapix\Core\Services;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Recursively redacts sensitive keys from log context and extra arrays
 * without discarding legitimate structured fields.
 */
final class SensitiveDataRedactor implements ProcessorInterface
{
    private const REDACTED_VALUE = '[REDACTED]';

    /** @var array<string, true> */
    private array $redactedKeys;

    /**
     * @param  list<string>  $redactedKeys
     */
    public function __construct(array $redactedKeys = [])
    {
        $this->redactedKeys = [];

        foreach ($redactedKeys as $key) {
            $this->redactedKeys[strtolower($key)] = true;
        }
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        if ($this->redactedKeys === []) {
            return $record;
        }

        return $record->with(
            message: $this->redactMessage($record->message),
            context: $this->redactArray($record->context),
            extra: $this->redactArray($record->extra),
        );
    }

    private function redactMessage(string $message): string
    {
        // Redact raw Bearer tokens or JWTs if accidentally interpolated into log messages
        $redacted = preg_replace('/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer ' . self::REDACTED_VALUE, $message);

        return is_string($redacted) ? $redacted : $message;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function redactArray(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && isset($this->redactedKeys[strtolower($key)])) {
                $sanitized[$key] = self::REDACTED_VALUE;

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->redactArray($value);

                continue;
            }

            if (is_string($value)) {
                $sanitized[$key] = $this->redactMessage($value);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }
}
