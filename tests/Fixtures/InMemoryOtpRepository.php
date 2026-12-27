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
        );
    }

    public function upsert(string $emailHash, string $otpHash, int $expiresAt, int $resendAvailableAt): void
    {
        $this->rows[$emailHash] = [
            'email_hash' => $emailHash,
            'otp_hash' => $otpHash,
            'attempts' => 0,
            'expires_at' => $expiresAt,
            'resend_available_at' => $resendAvailableAt,
        ];
    }

    public function incrementAttempts(string $emailHash): int
    {
        if (! isset($this->rows[$emailHash])) {
            return 0;
        }

        $this->rows[$emailHash]['attempts']++;

        return $this->rows[$emailHash]['attempts'];
    }

    public function consumeIfHashMatches(string $emailHash, string $expectedOtpHash): bool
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
}
