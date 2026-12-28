<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

use Illuminate\Database\Connection;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Database\SchemaResolver;
use stdClass;

/**
 * Multi-replica safe DB persistence for login OTP challenges (`credentials.auth_otps`).
 */
final class DatabaseOtpRepository implements OtpRepositoryInterface
{
    public function __construct(
        private readonly DatabaseManager $database,
    ) {}

    public function findByEmailHash(string $emailHash): ?OtpRecord
    {
        $this->database->boot();

        $row = $this->database->connection()
            ->table($this->table())
            ->where('email_hash', $emailHash)
            ->first();

        return $row instanceof stdClass ? $this->toRecord($row) : null;
    }

    public function upsert(string $emailHash, string $otpHash, int $expiresAt, int $resendAvailableAt): void
    {
        $this->database->boot();
        $table = $this->table();
        $nowSql = gmdate('Y-m-d H:i:s');

        $this->database->connection()
            ->table($table)
            ->upsert(
                [[
                    'email_hash' => $emailHash,
                    'otp_hash' => $otpHash,
                    'attempts' => 0,
                    'expires_at' => gmdate('Y-m-d H:i:s', $expiresAt),
                    'resend_available_at' => gmdate('Y-m-d H:i:s', $resendAvailableAt),
                    'created_at' => $nowSql,
                    'updated_at' => $nowSql,
                ]],
                ['email_hash'],
                ['otp_hash', 'attempts', 'expires_at', 'resend_available_at', 'updated_at'],
            );
    }

    public function issueIfAllowed(
        string $emailHash,
        string $otpHash,
        int $expiresAt,
        int $resendAvailableAt,
        int $now,
    ): bool {
        $this->database->boot();
        $table = $this->table();

        return $this->database->transaction(
            function (Connection $connection) use ($table, $emailHash, $otpHash, $expiresAt, $resendAvailableAt, $now): bool {
                $query = $connection->table($table)->where('email_hash', $emailHash);

                if ($connection->getDriverName() !== 'sqlite') {
                    $query->lockForUpdate();
                }

                $existingRow = $query->first();

                if ($existingRow instanceof stdClass) {
                    $existing = $this->toRecord($existingRow);

                    if (! $existing->isExpired($now) && $existing->isResendRateLimited($now)) {
                        return false;
                    }
                }

                $nowSql = gmdate('Y-m-d H:i:s', $now);

                $connection->table($table)->upsert(
                    [[
                        'email_hash' => $emailHash,
                        'otp_hash' => $otpHash,
                        'attempts' => 0,
                        'expires_at' => gmdate('Y-m-d H:i:s', $expiresAt),
                        'resend_available_at' => gmdate('Y-m-d H:i:s', $resendAvailableAt),
                        'created_at' => $nowSql,
                        'updated_at' => $nowSql,
                    ]],
                    ['email_hash'],
                    ['otp_hash', 'attempts', 'expires_at', 'resend_available_at', 'updated_at'],
                );

                return true;
            },
        );
    }

    public function incrementAttempts(string $emailHash, ?string $expectedOtpHash = null): int
    {
        $this->database->boot();
        $table = $this->table();

        return $this->database->transaction(
            static function (Connection $connection) use ($table, $emailHash, $expectedOtpHash): int {
                $query = $connection->table($table)->where('email_hash', $emailHash);

                if ($expectedOtpHash !== null) {
                    $query->where('otp_hash', $expectedOtpHash);
                }

                $affected = $query->increment('attempts', 1, ['updated_at' => gmdate('Y-m-d H:i:s')]);

                if ($affected === 0) {
                    return 0;
                }

                $select = $connection->table($table)->where('email_hash', $emailHash);

                if ($expectedOtpHash !== null) {
                    $select->where('otp_hash', $expectedOtpHash);
                }

                $attempts = $select->value('attempts');

                return is_numeric($attempts) ? (int) $attempts : 0;
            },
        );
    }

    public function consumeIfHashMatches(string $emailHash, string $expectedOtpHash): bool
    {
        return $this->deleteIfHashMatches($emailHash, $expectedOtpHash);
    }

    public function deleteIfHashMatches(string $emailHash, string $expectedOtpHash): bool
    {
        $this->database->boot();

        return $this->database->connection()
            ->table($this->table())
            ->where('email_hash', $emailHash)
            ->where('otp_hash', $expectedOtpHash)
            ->delete() === 1;
    }

    public function deleteByEmailHash(string $emailHash): void
    {
        $this->database->boot();

        $this->database->connection()
            ->table($this->table())
            ->where('email_hash', $emailHash)
            ->delete();
    }

    public function pruneExpired(?int $now = null): int
    {
        $this->database->boot();
        $cutoff = gmdate('Y-m-d H:i:s', $now ?? time());

        return $this->database->connection()
            ->table($this->table())
            ->where('expires_at', '<=', $cutoff)
            ->delete();
    }

    private function table(): string
    {
        return $this->database->table(SchemaResolver::CREDENTIALS, 'auth_otps');
    }

    private function toRecord(stdClass $row): OtpRecord
    {
        return new OtpRecord(
            emailHash: (string) ($row->email_hash ?? ''),
            otpHash: (string) ($row->otp_hash ?? ''),
            attempts: (int) ($row->attempts ?? 0),
            expiresAt: $this->toTimestamp($row->expires_at ?? 0),
            resendAvailableAt: $this->toTimestamp($row->resend_available_at ?? 0),
        );
    }

    private function toTimestamp(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            $parsed = strtotime($value . ' UTC');

            return $parsed !== false ? $parsed : 0;
        }

        return 0;
    }
}
