<?php

declare(strict_types=1);

namespace App\Modules\SystemSettings;

use JsonException;
use stdClass;

enum SystemSettingType: string
{
    case String = 'string';
    case Integer = 'integer';
    case Float = 'float';
    case Boolean = 'boolean';
    case Json = 'json';

    public static function parse(string $type): self
    {
        $normalized = strtolower(trim($type));

        return self::tryFrom($normalized) ?? throw SystemSettingsException::invalidType($type);
    }

    /**
     * Validates a value strictly against this declared type and serializes it canonically.
     *
     * Only `string` accepts `null`; `integer`, `float`, `boolean`, and `json` require
     * a non-null value matching their declared type.
     */
    public function validateAndSerialize(mixed $value, bool $allowCliStringCoercion = false): ?string
    {
        if ($value === null) {
            if ($this === self::String) {
                return null;
            }

            throw SystemSettingsException::invalidValueForType($this->value, 'null is not allowed for this type.');
        }

        return match ($this) {
            self::String => $this->serializeString($value),
            self::Integer => $this->serializeInteger($value, $allowCliStringCoercion),
            self::Float => $this->serializeFloat($value, $allowCliStringCoercion),
            self::Boolean => $this->serializeBoolean($value, $allowCliStringCoercion),
            self::Json => $this->serializeJson($value, $allowCliStringCoercion),
        };
    }

    public function deserialize(?string $raw): mixed
    {
        if ($raw === null) {
            return null;
        }

        return match ($this) {
            self::String => $raw,
            self::Integer => (int) $raw,
            self::Float => (float) $raw,
            self::Boolean => $raw === '1' || strtolower($raw) === 'true',
            self::Json => $this->decodeJson($raw),
        };
    }

    private function serializeString(mixed $value): string
    {
        if (! is_string($value)) {
            throw SystemSettingsException::invalidValueForType($this->value, 'expected a string.');
        }

        return $value;
    }

    private function serializeInteger(mixed $value, bool $allowCliStringCoercion): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if ($allowCliStringCoercion && is_string($value)) {
            $trimmed = trim($value);

            if (preg_match('/^-?\d+$/', $trimmed) !== 1) {
                throw SystemSettingsException::invalidValueForType($this->value, 'expected a base-10 integer.');
            }

            $parsed = filter_var($trimmed, FILTER_VALIDATE_INT);

            if ($parsed === false) {
                throw SystemSettingsException::invalidValueForType($this->value, 'integer value is out of 64-bit signed range.');
            }

            return (string) $parsed;
        }

        throw SystemSettingsException::invalidValueForType($this->value, 'expected an integer.');
    }

    private function serializeFloat(mixed $value, bool $allowCliStringCoercion): string
    {
        if (is_int($value) || is_float($value)) {
            $float = (float) $value;

            if (! is_finite($float)) {
                throw SystemSettingsException::invalidValueForType($this->value, 'expected a finite number.');
            }

            return $this->encodeLosslessFloat($float);
        }

        if ($allowCliStringCoercion && is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '' || ! is_numeric($trimmed)) {
                throw SystemSettingsException::invalidValueForType($this->value, 'expected a finite number.');
            }

            $float = (float) $trimmed;

            if (! is_finite($float)) {
                throw SystemSettingsException::invalidValueForType($this->value, 'expected a finite number.');
            }

            return $this->encodeLosslessFloat($float);
        }

        throw SystemSettingsException::invalidValueForType($this->value, 'expected a finite number.');
    }

    private function serializeBoolean(mixed $value, bool $allowCliStringCoercion): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($allowCliStringCoercion && is_string($value)) {
            $normalized = strtolower(trim($value));

            if (in_array($normalized, ['true', '1', 'yes', 'on'], true)) {
                return 'true';
            }

            if (in_array($normalized, ['false', '0', 'no', 'off'], true)) {
                return 'false';
            }
        }

        throw SystemSettingsException::invalidValueForType($this->value, 'expected a boolean.');
    }

    private function serializeJson(mixed $value, bool $allowCliStringCoercion): string
    {
        if ($value instanceof stdClass || is_array($value)) {
            try {
                return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } catch (JsonException) {
                throw SystemSettingsException::invalidValueForType($this->value, 'value is not JSON-serializable.');
            }
        }

        if ($allowCliStringCoercion && is_string($value)) {
            try {
                // Decode with associative=false to preserve exact `{}` object vs `[]` array distinction
                $decoded = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw SystemSettingsException::invalidValueForType($this->value, 'invalid JSON string.');
            }

            if (! ($decoded instanceof stdClass) && ! is_array($decoded)) {
                throw SystemSettingsException::invalidValueForType($this->value, 'expected a JSON object or array.');
            }

            return json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        throw SystemSettingsException::invalidValueForType($this->value, 'expected a JSON object or array.');
    }

    private function decodeJson(string $raw): mixed
    {
        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if ($decoded instanceof stdClass) {
            // Preserve empty object `{}` as stdClass so JSON round-trips cleanly as `{}` instead of `[]`
            if (get_object_vars($decoded) === []) {
                return new stdClass();
            }

            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        }

        if (is_array($decoded)) {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        }

        return $decoded;
    }

    private function encodeLosslessFloat(float $float): string
    {
        try {
            return json_encode($float, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw SystemSettingsException::invalidValueForType($this->value, 'expected a finite number.');
        }
    }
}
