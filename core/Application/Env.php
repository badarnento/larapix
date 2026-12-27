<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

final class Env
{
    public static function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $_ENV)) {
            return self::normalize($_ENV[$key]);
        }

        if (array_key_exists($key, $_SERVER)) {
            return self::normalize($_SERVER[$key]);
        }

        $value = getenv($key);

        if ($value === false) {
            return $default;
        }

        return self::normalize($value);
    }

    public static function string(string $key, string $default = ''): string
    {
        $value = self::get($key, $default);

        return is_scalar($value) ? (string) $value : $default;
    }

    public static function nullableString(string $key, ?string $default = null): ?string
    {
        $value = self::get($key, $default);

        if ($value === null || $value === '') {
            return $default;
        }

        return is_scalar($value) ? (string) $value : $default;
    }

    public static function int(string $key, int $default = 0): int
    {
        $value = self::get($key, $default);

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key, $default);

        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                'true', '(true)', '1', 'yes', 'on' => true,
                'false', '(false)', '0', 'no', 'off', '' => false,
                default => $default,
            };
        }

        return $default;
    }

    private static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        return match (strtolower($trimmed)) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            'null', '(null)' => null,
            'empty', '(empty)' => '',
            default => $value,
        };
    }
}
