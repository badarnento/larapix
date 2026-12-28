<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

interface OtpRepositoryInterface
{
    public function findByEmailHash(string $emailHash): ?OtpRecord;

    public function upsert(
        string $emailHash,
        string $otpHash,
        int $expiresAt,
        int $resendAvailableAt,
        int|string|null $userId = null,
    ): void;

    /**
     * Atomically checks resend cooldown under a lock/transaction and upserts the OTP challenge.
     * Returns false when an unexpired challenge is still within its resend cooldown window.
     */
    public function issueIfAllowed(
        string $emailHash,
        string $otpHash,
        int $expiresAt,
        int $resendAvailableAt,
        int $now,
        int|string|null $userId = null,
    ): bool;

    /**
     * Atomically increments the failed-attempt counter (guarded by expected hash when provided)
     * and returns the new total.
     */
    public function incrementAttempts(string $emailHash, ?string $expectedOtpHash = null): int;

    /**
     * Atomically deletes the OTP row only if the stored hash still matches (single-use guarantee).
     */
    public function consumeIfHashMatches(string $emailHash, string $expectedOtpHash): bool;

    public function deleteIfHashMatches(string $emailHash, string $expectedOtpHash): bool;

    public function deleteByEmailHash(string $emailHash): void;

    public function deleteByUserId(int|string $userId): void;

    /**
     * Deletes all expired OTP challenge rows and returns the number of deleted rows.
     */
    public function pruneExpired(?int $now = null): int;
}
