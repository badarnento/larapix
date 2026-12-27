<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

interface OtpRepositoryInterface
{
    public function findByEmailHash(string $emailHash): ?OtpRecord;

    public function upsert(string $emailHash, string $otpHash, int $expiresAt, int $resendAvailableAt): void;

    /**
     * Atomically increments the failed-attempt counter and returns the new total.
     */
    public function incrementAttempts(string $emailHash): int;

    /**
     * Atomically deletes the OTP row only if the stored hash still matches (single-use guarantee).
     */
    public function consumeIfHashMatches(string $emailHash, string $expectedOtpHash): bool;

    public function deleteByEmailHash(string $emailHash): void;
}
