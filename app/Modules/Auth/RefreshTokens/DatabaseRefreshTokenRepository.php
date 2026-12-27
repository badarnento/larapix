<?php

declare(strict_types=1);

namespace App\Modules\Auth\RefreshTokens;

use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Database\SchemaResolver;
use stdClass;

/**
 * Driver-aware persistence for DB-backed refresh sessions (`credentials.refresh_sessions` on pgsql/sqlsrv).
 * One row per device session, rotated in-place with Compare-and-Swap and zero-Redis reuse grace tracking.
 */
final class DatabaseRefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    public function __construct(
        private readonly DatabaseManager $database,
    ) {}

    public function create(
        int|string $userId,
        string $sessionId,
        string $tokenHash,
        string $accessTokenHash,
        int $expiresAt,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): RefreshTokenRecord {
        $this->database->boot();
        $now = gmdate('Y-m-d H:i:s');
        $expiresAtSql = gmdate('Y-m-d H:i:s', $expiresAt);

        $id = (int) $this->database->connection()
            ->table($this->table())
            ->insertGetId([
                'user_id' => $userId,
                'session_id' => $sessionId,
                'token_hash' => $tokenHash,
                'previous_token_hash' => null,
                'rotated_at' => null,
                'access_token_hash' => $accessTokenHash,
                'expires_at' => $expiresAtSql,
                'last_used_at' => null,
                'revoked_at' => null,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        return new RefreshTokenRecord(
            id: $id,
            userId: $userId,
            sessionId: $sessionId,
            tokenHash: $tokenHash,
            accessTokenHash: $accessTokenHash,
            expiresAt: $expiresAt,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
        );
    }

    public function findByTokenHash(string $tokenHash): ?RefreshTokenRecord
    {
        $this->database->boot();

        $row = $this->database->connection()
            ->table($this->table())
            ->where('token_hash', $tokenHash)
            ->first();

        return $row instanceof stdClass ? $this->toRecord($row) : null;
    }

    public function findByPreviousTokenHash(string $tokenHash): ?RefreshTokenRecord
    {
        $this->database->boot();

        $row = $this->database->connection()
            ->table($this->table())
            ->where('previous_token_hash', $tokenHash)
            ->first();

        return $row instanceof stdClass ? $this->toRecord($row) : null;
    }

    public function findActiveByAccessToken(
        string $sessionId,
        int|string $userId,
        string $accessTokenHash,
    ): ?RefreshTokenRecord {
        $this->database->boot();
        $sessionsTable = $this->table();
        $usersTable = $this->usersTable();
        $now = gmdate('Y-m-d H:i:s');

        $row = $this->database->connection()
            ->table($sessionsTable)
            ->join($usersTable, $usersTable . '.id', '=', $sessionsTable . '.user_id')
            ->where($sessionsTable . '.session_id', $sessionId)
            ->where($sessionsTable . '.user_id', $userId)
            ->where($sessionsTable . '.access_token_hash', $accessTokenHash)
            ->whereNull($sessionsTable . '.revoked_at')
            ->where($sessionsTable . '.expires_at', '>', $now)
            ->where($usersTable . '.is_active', true)
            ->select($sessionsTable . '.*')
            ->first();

        return $row instanceof stdClass ? $this->toRecord($row) : null;
    }

    public function rotateInPlace(
        string $sessionId,
        string $previousTokenHash,
        string $newTokenHash,
        string $newAccessTokenHash,
        int $newExpiresAt,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): bool {
        $this->database->boot();
        $now = gmdate('Y-m-d H:i:s');

        $updated = $this->database->connection()
            ->table($this->table())
            ->where('session_id', $sessionId)
            ->where('token_hash', $previousTokenHash)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $now)
            ->update([
                'previous_token_hash' => $previousTokenHash,
                'rotated_at' => $now,
                'token_hash' => $newTokenHash,
                'access_token_hash' => $newAccessTokenHash,
                'expires_at' => gmdate('Y-m-d H:i:s', $newExpiresAt),
                'last_used_at' => $now,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'updated_at' => $now,
            ]);

        return $updated === 1;
    }

    public function revokeBySessionId(string $sessionId, int|string|null $userId = null): bool
    {
        $this->database->boot();
        $now = gmdate('Y-m-d H:i:s');

        $query = $this->database->connection()
            ->table($this->table())
            ->where('session_id', $sessionId)
            ->whereNull('revoked_at');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        return $query->update([
            'revoked_at' => $now,
            'updated_at' => $now,
        ]) > 0;
    }

    public function revokeByAccessToken(string $sessionId, int|string $userId, string $accessTokenHash): bool
    {
        $this->database->boot();
        $now = gmdate('Y-m-d H:i:s');

        return $this->database->connection()
            ->table($this->table())
            ->where('session_id', $sessionId)
            ->where('user_id', $userId)
            ->where('access_token_hash', $accessTokenHash)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => $now,
                'updated_at' => $now,
            ]) === 1;
    }

    public function revokeAllForUser(int|string $userId): int
    {
        $this->database->boot();
        $now = gmdate('Y-m-d H:i:s');

        return $this->database->connection()
            ->table($this->table())
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => $now,
                'updated_at' => $now,
            ]);
    }

    public function countActiveForUser(int|string $userId): int
    {
        $this->database->boot();
        $now = gmdate('Y-m-d H:i:s');

        return $this->database->connection()
            ->table($this->table())
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $now)
            ->count();
    }

    public function findOldestActiveForUser(int|string $userId): ?RefreshTokenRecord
    {
        $this->database->boot();
        $now = gmdate('Y-m-d H:i:s');

        $row = $this->database->connection()
            ->table($this->table())
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $now)
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->first();

        return $row instanceof stdClass ? $this->toRecord($row) : null;
    }

    public function pruneExpiredOrRevoked(int $retentionDays = 30): int
    {
        $this->database->boot();
        $cutoff = gmdate('Y-m-d H:i:s', time() - (max(0, $retentionDays) * 86400));

        return $this->database->connection()
            ->table($this->table())
            ->where(static function ($query) use ($cutoff): void {
                $query->where(static function ($sub) use ($cutoff): void {
                    $sub->whereNotNull('revoked_at')
                        ->where('revoked_at', '<=', $cutoff);
                })->orWhere('expires_at', '<=', $cutoff);
            })
            ->delete();
    }

    private function table(): string
    {
        return $this->database->table(SchemaResolver::CREDENTIALS, 'refresh_sessions');
    }

    private function usersTable(): string
    {
        return $this->database->table(SchemaResolver::CREDENTIALS, 'users');
    }

    private function toRecord(stdClass $row): RefreshTokenRecord
    {
        $rawUserId = $row->user_id ?? 0;
        $userId = is_int($rawUserId) || (is_string($rawUserId) && ctype_digit($rawUserId))
            ? (int) $rawUserId
            : (string) $rawUserId;

        return new RefreshTokenRecord(
            id: (int) ($row->id ?? 0),
            userId: $userId,
            sessionId: (string) ($row->session_id ?? ''),
            tokenHash: (string) ($row->token_hash ?? ''),
            accessTokenHash: (string) ($row->access_token_hash ?? ''),
            expiresAt: $this->toTimestamp($row->expires_at ?? 0) ?? 0,
            previousTokenHash: is_string($row->previous_token_hash ?? null) ? $row->previous_token_hash : null,
            rotatedAt: $this->toTimestamp($row->rotated_at ?? null),
            lastUsedAt: $this->toTimestamp($row->last_used_at ?? null),
            revokedAt: $this->toTimestamp($row->revoked_at ?? null),
            ipAddress: is_string($row->ip_address ?? null) ? $row->ip_address : null,
            userAgent: is_string($row->user_agent ?? null) ? $row->user_agent : null,
        );
    }

    private function toTimestamp(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            $parsed = strtotime($value . ' UTC');

            return $parsed !== false ? $parsed : null;
        }

        return null;
    }
}
