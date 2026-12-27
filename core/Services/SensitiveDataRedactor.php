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
            context: $this->redactArray($record->context),
            extra: $this->redactArray($record->extra),
        );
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

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }
}
