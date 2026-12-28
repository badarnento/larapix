<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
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

    public function upsert(
        string $emailHash,
        string $otpHash,
        int $expiresAt,
        int $resendAvailableAt,
        int|string|null $userId = null,
    ): void {
        $this->database->boot();
        $table = $this->table();
        $nowSql = gmdate('Y-m-d H:i:s');

        $this->database->connection()
            ->table($table)
            ->upsert(
                [[
                    'email_hash' => $emailHash,
                    'user_id' => $userId,
                    'otp_hash' => $otpHash,
                    'attempts' => 0,
                    'expires_at' => gmdate('Y-m-d H:i:s', $expiresAt),
                    'resend_available_at' => gmdate('Y-m-d H:i:s', $resendAvailableAt),
                    'created_at' => $nowSql,
                    'updated_at' => $nowSql,
                ]],
                ['email_hash'],
                ['user_id', 'otp_hash', 'attempts', 'expires_at', 'resend_available_at', 'updated_at'],
            );
    }

    public function issueIfAllowed(
        string $emailHash,
        string $otpHash,
        int $expiresAt,
        int $resendAvailableAt,
        int $now,
        int|string|null $userId = null,
    ): bool {
        $this->database->boot();
        $table = $this->table();

        return $this->database->transaction(
            function (Connection $connection) use ($table, $emailHash, $otpHash, $expiresAt, $resendAvailableAt, $now, $userId): bool {
                $driver = strtolower($connection->getDriverName());

                // On PostgreSQL, serialize per-email issuance even when no row exists yet
                if ($driver === 'pgsql') {
                    $connection->selectOne("SELECT pg_advisory_xact_lock(hashtext('larapix_otp'), hashtext(?))", [$emailHash]);
                }

                $nowSql = gmdate('Y-m-d H:i:s', $now);
                $updatePayload = [
                    'user_id' => $userId,
                    'otp_hash' => $otpHash,
                    'attempts' => 0,
                    'expires_at' => gmdate('Y-m-d H:i:s', $expiresAt),
                    'resend_available_at' => gmdate('Y-m-d H:i:s', $resendAvailableAt),
                    'updated_at' => $nowSql,
                ];

                // 1. Atomic conditional update when an existing challenge is expired or past cooldown
                $updated = $connection->table($table)
                    ->where('email_hash', $emailHash)
                    ->where(static function ($query) use ($nowSql): void {
                        $query->where('expires_at', '<=', $nowSql)
                            ->orWhere('resend_available_at', '<=', $nowSql);
                    })
                    ->update($updatePayload);

                if ($updated === 1) {
                    return true;
                }

                // 2. If an unexpired row already exists inside cooldown, refuse immediately
                if ($connection->table($table)->where('email_hash', $emailHash)->exists()) {
                    return false;
                }

                // 3. First-time issuance: rely on primary/unique key atomicity on non-advisory-lock drivers
                try {
                    $connection->table($table)->insert([
                        'email_hash' => $emailHash,
                        ...$updatePayload,
                        'created_at' => $nowSql,
                    ]);

                    return true;
                } catch (QueryException $exception) {
                    if ($this->isUniqueConstraintViolation($exception)) {
                        return false;
                    }

                    throw $exception;
                }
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

    public function deleteByUserId(int|string $userId): void
    {
        $this->database->boot();

        $this->database->connection()
            ->table($this->table())
            ->where('user_id', $userId)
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

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $message = strtolower($exception->getMessage());

        return $sqlState === '23505'
            || ($sqlState === '23000' && (str_contains($message, 'unique') || str_contains($message, 'duplicate')));
    }

    private function table(): string
    {
        return $this->database->table(SchemaResolver::CREDENTIALS, 'auth_otps');
    }

    private function toRecord(stdClass $row): OtpRecord
    {
        $rawUserId = $row->user_id ?? null;
        $userId = null;

        if (is_int($rawUserId)) {
            $userId = $rawUserId;
        } elseif (is_string($rawUserId) && $rawUserId !== '') {
            $userId = ctype_digit($rawUserId) ? (int) $rawUserId : $rawUserId;
        }

        return new OtpRecord(
            emailHash: (string) ($row->email_hash ?? ''),
            otpHash: (string) ($row->otp_hash ?? ''),
            attempts: (int) ($row->attempts ?? 0),
            expiresAt: $this->toTimestamp($row->expires_at ?? 0),
            resendAvailableAt: $this->toTimestamp($row->resend_available_at ?? 0),
            userId: $userId,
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
