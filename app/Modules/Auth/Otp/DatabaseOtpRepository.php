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

        $this->database->transaction(
            static function (Connection $connection) use ($table, $emailHash, $otpHash, $expiresAt, $resendAvailableAt): void {
                $now = gmdate('Y-m-d H:i:s');
                $payload = [
                    'otp_hash' => $otpHash,
                    'attempts' => 0,
                    'expires_at' => gmdate('Y-m-d H:i:s', $expiresAt),
                    'resend_available_at' => gmdate('Y-m-d H:i:s', $resendAvailableAt),
                    'updated_at' => $now,
                ];

                $exists = $connection->table($table)
                    ->where('email_hash', $emailHash)
                    ->exists();

                if ($exists) {
                    $connection->table($table)
                        ->where('email_hash', $emailHash)
                        ->update($payload);

                    return;
                }

                $connection->table($table)->insert([
                    'email_hash' => $emailHash,
                    ...$payload,
                    'created_at' => $now,
                ]);
            },
        );
    }

    public function incrementAttempts(string $emailHash): int
    {
        $this->database->boot();
        $table = $this->table();

        return $this->database->transaction(
            static function (Connection $connection) use ($table, $emailHash): int {
                $connection->table($table)
                    ->where('email_hash', $emailHash)
                    ->increment('attempts', 1, ['updated_at' => gmdate('Y-m-d H:i:s')]);

                $attempts = $connection->table($table)
                    ->where('email_hash', $emailHash)
                    ->value('attempts');

                return is_numeric($attempts) ? (int) $attempts : 0;
            },
        );
    }

    public function consumeIfHashMatches(string $emailHash, string $expectedOtpHash): bool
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
