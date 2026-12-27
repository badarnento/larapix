<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class OtpException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = Response::HTTP_UNAUTHORIZED,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function disabled(): self
    {
        return new self('OTP authentication is not enabled.', Response::HTTP_BAD_REQUEST);
    }

    public static function rateLimited(): self
    {
        return new self('Please wait before requesting another OTP.', Response::HTTP_TOO_MANY_REQUESTS);
    }

    public static function invalidOrExpired(): self
    {
        return new self('OTP is invalid or expired.', Response::HTTP_UNAUTHORIZED);
    }

    public static function tooManyAttempts(): self
    {
        return new self('Too many incorrect OTP attempts. Please request a new OTP.', Response::HTTP_TOO_MANY_REQUESTS);
    }

    public static function deliveryFailed(Throwable $previous): self
    {
        return new self('Failed to deliver OTP. Please try again.', Response::HTTP_SERVICE_UNAVAILABLE, $previous);
    }
}
