<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

final readonly class OtpRecord
{
    public function __construct(
        public string $emailHash,
        public string $otpHash,
        public int $attempts,
        public int $expiresAt,
        public int $resendAvailableAt,
        public int|string|null $userId = null,
    ) {}

    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt <= ($now ?? time());
    }

    public function isResendRateLimited(?int $now = null): bool
    {
        return $this->resendAvailableAt > ($now ?? time());
    }
}
