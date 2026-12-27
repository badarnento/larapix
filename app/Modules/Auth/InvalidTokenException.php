<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use RuntimeException;
use Throwable;

final class InvalidTokenException extends RuntimeException
{
    public static function malformed(string $reason = 'Token is invalid.', ?Throwable $previous = null): self
    {
        return new self($reason, 0, $previous);
    }

    public static function expired(?Throwable $previous = null): self
    {
        return new self('Token has expired.', 0, $previous);
    }
}
