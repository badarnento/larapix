<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Modules\Auth\Otp\OtpRecord;
use App\Modules\Auth\Otp\OtpRepositoryInterface;

final class InMemoryOtpRepository implements OtpRepositoryInterface
{
    /**
     * @var array<string, array{
     *     email_hash: string,
     *     user_id: int|string|null,
     *     otp_hash: string,
     *     attempts: int,
     *     expires_at: int,
     *     resend_available_at: int
     * }>
     */
    private array $rows = [];

    public function findByEmailHash(string $emailHash): ?OtpRecord
    {
        if (! isset($this->rows[$emailHash])) {
            return null;
        }

        $row = $this->rows[$emailHash];

        return new OtpRecord(
            emailHash: $row['email_hash'],
            otpHash: $row['otp_hash'],
            attempts: $row['attempts'],
            expiresAt: $row['expires_at'],
            resendAvailableAt: $row['resend_available_at'],
            userId: $row['user_id'],
        );
    }

    public function upsert(
        string $emailHash,
        string $otpHash,
        int $expiresAt,
        int $resendAvailableAt,
        int|string|null $userId = null,
    ): void {
        $this->rows[$emailHash] = [
            'email_hash' => $emailHash,
            'user_id' => $userId,
            'otp_hash' => $otpHash,
            'attempts' => 0,
            'expires_at' => $expiresAt,
            'resend_available_at' => $resendAvailableAt,
        ];
    }

    public function issueIfAllowed(
        string $emailHash,
        string $otpHash,
        int $expiresAt,
        int $resendAvailableAt,
        int $now,
        int|string|null $userId = null,
    ): bool {
        $existing = $this->findByEmailHash($emailHash);

        if ($existing !== null && ! $existing->isExpired($now) && $existing->isResendRateLimited($now)) {
            return false;
        }

        $this->upsert($emailHash, $otpHash, $expiresAt, $resendAvailableAt, $userId);

        return true;
    }

    public function incrementAttempts(string $emailHash, ?string $expectedOtpHash = null): int
    {
        if (! isset($this->rows[$emailHash])) {
            return 0;
        }

        if ($expectedOtpHash !== null && $this->rows[$emailHash]['otp_hash'] !== $expectedOtpHash) {
            return 0;
        }

        $this->rows[$emailHash]['attempts']++;

        return $this->rows[$emailHash]['attempts'];
    }

    public function consumeIfHashMatches(string $emailHash, string $expectedOtpHash): bool
    {
        return $this->deleteIfHashMatches($emailHash, $expectedOtpHash);
    }

    public function deleteIfHashMatches(string $emailHash, string $expectedOtpHash): bool
    {
        if (! isset($this->rows[$emailHash]) || $this->rows[$emailHash]['otp_hash'] !== $expectedOtpHash) {
            return false;
        }

        unset($this->rows[$emailHash]);

        return true;
    }

    public function deleteByEmailHash(string $emailHash): void
    {
        unset($this->rows[$emailHash]);
    }

    public function deleteByUserId(int|string $userId): void
    {
        foreach ($this->rows as $hash => $row) {
            if ($row['user_id'] !== null && (string) $row['user_id'] === (string) $userId) {
                unset($this->rows[$hash]);
            }
        }
    }

    public function pruneExpired(?int $now = null): int
    {
        $cutoff = $now ?? time();
        $pruned = 0;

        foreach ($this->rows as $hash => $row) {
            if ($row['expires_at'] <= $cutoff) {
                unset($this->rows[$hash]);
                $pruned++;
            }
        }

        return $pruned;
    }
}
