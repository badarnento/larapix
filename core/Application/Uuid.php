<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

/**
 * Zero-dependency RFC 9562 UUIDv7 generator and validator.
 */
final class Uuid
{
    public static function generate(): string
    {
        $timestampMs = (int) floor(microtime(true) * 1000);
        $timeHex = str_pad(dechex($timestampMs), 12, '0', STR_PAD_LEFT);
        $randomBytes = random_bytes(10);

        $randomBytes[0] = chr((ord($randomBytes[0]) & 0x0F) | 0x70); // Version 7
        $randomBytes[2] = chr((ord($randomBytes[2]) & 0x3F) | 0x80); // Variant RFC 4122/9562

        $randHex = bin2hex($randomBytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($timeHex, 0, 8),
            substr($timeHex, 8, 4),
            substr($randHex, 0, 4),
            substr($randHex, 4, 4),
            substr($randHex, 8, 12),
        );
    }

    public static function isValid(string $value): bool
    {
        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value,
        ) === 1;
    }
}
