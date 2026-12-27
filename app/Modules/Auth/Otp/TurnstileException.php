<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

use RuntimeException;

final class TurnstileException extends RuntimeException
{
    public static function missingToken(): self
    {
        return new self('Turnstile verification token is required.');
    }

    public static function verificationFailed(): self
    {
        return new self('Turnstile verification failed. Please try again.');
    }
}
