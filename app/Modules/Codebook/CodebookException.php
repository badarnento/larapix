<?php

declare(strict_types=1);

namespace App\Modules\Codebook;

use RuntimeException;

final class CodebookException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 400,
    ) {
        parent::__construct($message);
    }

    public static function setNotFound(string $code): self
    {
        return new self(sprintf('Codebook set "%s" was not found.', $code), 404);
    }

    public static function setAlreadyExists(string $code): self
    {
        return new self(sprintf('Codebook set "%s" already exists.', $code), 409);
    }

    public static function itemNotFound(string $setCode, string $itemCode): self
    {
        return new self(sprintf('Codebook item "%s" in set "%s" was not found.', $itemCode, $setCode), 404);
    }

    public static function itemAlreadyExists(string $setCode, string $itemCode): self
    {
        return new self(sprintf('Codebook item "%s" already exists in set "%s".', $itemCode, $setCode), 409);
    }

    public static function invalidCode(string $label, string $code): self
    {
        return new self(
            sprintf('Invalid %s "%s". Use lowercase letters, digits, hyphens, or underscores (1-64 chars).', $label, $code),
            422,
        );
    }
}
