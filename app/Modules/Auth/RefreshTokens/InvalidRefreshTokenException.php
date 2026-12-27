<?php

declare(strict_types=1);

namespace App\Modules\Auth\RefreshTokens;

use RuntimeException;

final class InvalidRefreshTokenException extends RuntimeException
{
    public static function notFound(): self
    {
        return new self('Invalid refresh token.');
    }

    public static function expired(): self
    {
        return new self('Refresh token has expired. Please login again.');
    }

    public static function reuseDetected(): self
    {
        return new self('Refresh token reuse detected. Session family has been revoked.');
    }
}
