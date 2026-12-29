<?php

declare(strict_types=1);

namespace App\Modules\SystemSettings;

use RuntimeException;

final class SystemSettingsException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 400,
    ) {
        parent::__construct($message);
    }

    public static function notFound(string $group, string $key): self
    {
        return new self(sprintf('System setting "%s.%s" was not found.', $group, $key), 404);
    }

    public static function invalidIdentifier(string $label, string $value): self
    {
        return new self(
            sprintf('Invalid setting %s "%s". Use lowercase letters, digits, dots, hyphens, or underscores.', $label, $value),
            422,
        );
    }

    public static function invalidType(string $type): self
    {
        return new self(
            sprintf('Unsupported setting type "%s". Allowed types: string, integer, float, boolean, json.', $type),
            422,
        );
    }

    public static function invalidValueForType(string $type, string $reason): self
    {
        return new self(sprintf('Invalid value for setting type "%s": %s', $type, $reason), 422);
    }

    public static function forbiddenBootstrapKey(string $group, string $key): self
    {
        return new self(
            sprintf(
                'Setting "%s.%s" is reserved for bootstrap/infrastructure secrets and must never be stored in SystemSettings.',
                $group,
                $key,
            ),
            422,
        );
    }

    public static function encryptedCannotBePublic(string $group, string $key): self
    {
        return new self(
            sprintf('Encrypted setting "%s.%s" cannot be marked public.', $group, $key),
            422,
        );
    }

    public static function cannotDowngradeEncryption(string $group, string $key): self
    {
        return new self(
            sprintf(
                'Setting "%s.%s" is encrypted and cannot be downgraded to plaintext without explicit confirmation.',
                $group,
                $key,
            ),
            422,
        );
    }

    public static function invalidCacheClearOptions(): self
    {
        return new self(
            'Both --group and --key must be provided together, or omit both to invalidate all SystemSettings caches.',
            422,
        );
    }
}
