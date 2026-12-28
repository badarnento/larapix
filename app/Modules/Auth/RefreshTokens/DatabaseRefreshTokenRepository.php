<?php

declare(strict_types=1);

namespace App\Modules\Auth\RefreshTokens;

use Illuminate\Database\Connection;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Database\SchemaResolver;
use stdClass;

/**
 * Driver-aware persistence for DB-backed refresh sessions (`credentials.refresh_sessions`)
 * and token replay history (`credentials.refresh_token_history`).
 * One row per device session, rotated atomically in-place with Compare-and-Swap.
 */
final class DatabaseRefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly bool $requireAbsoluteExpiry = false,
    ) {}

    public function lockUser(int|string $userId): void
    {
        $this->database->boot();
        $connection = $this->database->connection();
        $driver = strtolower($connection->getDriverName());

        if ($driver === 'sqlite') {
            $connection->table($this->usersTable())
                ->where('id', $userId)
                ->update(['updated_at' => gmdate('Y-m-d H:i:s')]);

            return;
        }

        $connection->table($this->usersTable())
            ->where('id', $userId)
            ->lockForUpdate()
            ->first();
    }

    public function create(
        int|string $userId,
        string $sessionId,
        string $tokenHash,
        string $accessTokenHash,
        int $expiresAt,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?int $absoluteExpiresAt = null,
    ): RefreshTokenRecord {
        $this->database->boot();
        $now = gmdate('Y-m-d H:i:s');
        $effectiveExpiresAt = $absoluteExpiresAt !== null ? min($expiresAt, $absoluteExpiresAt) : $expiresAt;
        $expiresAtSql = gmdate('Y-m-d H:i:s', $effectiveExpiresAt);
        $absoluteExpiresAtSql = $absoluteExpiresAt !== null ? gmdate('Y-m-d H:i:s', $absoluteExpiresAt) : null;
        $safeUserAgent = $this->normalizeUserAgent($userAgent);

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
                'absolute_expires_at' => $absoluteExpiresAtSql,
                'generation' => 1,
                'last_used_at' => null,
                'revoked_at' => null,
                'ip_address' => $ipAddress,
                'user_agent' => $safeUserAgent,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        return new RefreshTokenRecord(
            id: $id,
            userId: $userId,
            sessionId: $sessionId,
            tokenHash: $tokenHash,
            accessTokenHash: $accessTokenHash,
            expiresAt: $effectiveExpiresAt,
            ipAddress: $ipAddress,
            userAgent: $safeUserAgent,
            absoluteExpiresAt: $absoluteExpiresAt,
            generation: 1,
        );
    }

    public function createWithSessionLimit(
        int|string $userId,
        int $maxSessions,
        string $sessionId,
        string $tokenHash,
        string $accessTokenHash,
        int $expiresAt,
        ?int $absoluteExpiresAt = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): RefreshTokenRecord {
        $this->database->boot();
        $limit = max(1, $maxSessions);
        $sessionsTable = $this->table();
        $usersTable = $this->usersTable();
        $safeUserAgent = $this->normalizeUserAgent($userAgent);

        return $this->database->transaction(
            function (Connection $connection) use (
                $sessionsTable,
                $usersTable,
                $userId,
                $limit,
                $sessionId,
                $tokenHash,
                $accessTokenHash,
                $expiresAt,
                $absoluteExpiresAt,
                $ipAddress,
                $safeUserAgent,
            ): RefreshTokenRecord {
                // Serialize concurrent session creation per user on row-locking drivers
                if ($connection->getDriverName() !== 'sqlite') {
                    $connection->table($usersTable)->where('id', $userId)->lockForUpdate()->first();
                }

                $nowSql = gmdate('Y-m-d H:i:s');

                $activeIds = $connection->table($sessionsTable)
                    ->where('user_id', $userId)
                    ->whereNull('revoked_at')
                    ->where('expires_at', '>', $nowSql)
                    ->where(static function ($query) use ($nowSql): void {
                        $query->whereNull('absolute_expires_at')
                            ->orWhere('absolute_expires_at', '>', $nowSql);
                    })
                    ->orderBy('created_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->pluck('id')
                    ->all();

                $excess = count($activeIds) - ($limit - 1);

                if ($excess > 0) {
                    $idsToEvict = array_slice($activeIds, 0, $excess);
                    $connection->table($sessionsTable)
                        ->whereIn('id', $idsToEvict)
                        ->update([
                            'revoked_at' => $nowSql,
                            'updated_at' => $nowSql,
                        ]);
                }

                $effectiveExpiresAt = $absoluteExpiresAt !== null ? min($expiresAt, $absoluteExpiresAt) : $expiresAt;
                $id = (int) $connection->table($sessionsTable)->insertGetId([
                    'user_id' => $userId,
                    'session_id' => $sessionId,
                    'token_hash' => $tokenHash,
                    'previous_token_hash' => null,
                    'rotated_at' => null,
                    'access_token_hash' => $accessTokenHash,
                    'expires_at' => gmdate('Y-m-d H:i:s', $effectiveExpiresAt),
                    'absolute_expires_at' => $absoluteExpiresAt !== null ? gmdate('Y-m-d H:i:s', $absoluteExpiresAt) : null,
                    'generation' => 1,
                    'last_used_at' => null,
                    'revoked_at' => null,
                    'ip_address' => $ipAddress,
                    'user_agent' => $safeUserAgent,
                    'created_at' => $nowSql,
                    'updated_at' => $nowSql,
                ]);

                return new RefreshTokenRecord(
                    id: $id,
                    userId: $userId,
                    sessionId: $sessionId,
                    tokenHash: $tokenHash,
                    accessTokenHash: $accessTokenHash,
                    expiresAt: $effectiveExpiresAt,
                    ipAddress: $ipAddress,
                    userAgent: $safeUserAgent,
                    absoluteExpiresAt: $absoluteExpiresAt,
                    generation: 1,
                );
            },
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

    public function findByHistoricalTokenHash(string $tokenHash): ?array
    {
        $this->database->boot();
        $historyTable = $this->historyTable();
        $sessionsTable = $this->table();

        $row = $this->database->connection()
            ->table($historyTable)
            ->join($sessionsTable, $sessionsTable . '.session_id', '=', $historyTable . '.session_id')
            ->where($historyTable . '.token_hash', $tokenHash)
            ->select([
                $sessionsTable . '.*',
                $historyTable . '.generation as history_generation',
                $historyTable . '.consumed_at as history_consumed_at',
            ])
            ->first();

        if (! $row instanceof stdClass) {
            return null;
        }

        return [
            'session' => $this->toRecord($row),
            'generation' => (int) ($row->history_generation ?? 1),
            'consumed_at' => $this->toTimestamp($row->history_consumed_at ?? null) ?? 0,
        ];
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

        $query = $this->database->connection()
            ->table($sessionsTable)
            ->join($usersTable, $usersTable . '.id', '=', $sessionsTable . '.user_id')
            ->where($sessionsTable . '.session_id', $sessionId)
            ->where($sessionsTable . '.user_id', $userId)
            ->where($sessionsTable . '.access_token_hash', $accessTokenHash)
            ->whereNull($sessionsTable . '.revoked_at')
            ->where($sessionsTable . '.expires_at', '>', $now)
            ->where($usersTable . '.is_active', true);

        if ($this->requireAbsoluteExpiry) {
            $query->whereNotNull($sessionsTable . '.absolute_expires_at')
                ->where($sessionsTable . '.absolute_expires_at', '>', $now);
        } else {
            $query->where(static function ($sub) use ($sessionsTable, $now): void {
                $sub->whereNull($sessionsTable . '.absolute_expires_at')
                    ->orWhere($sessionsTable . '.absolute_expires_at', '>', $now);
            });
        }

        $row = $query->select($sessionsTable . '.*')->first();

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
        $sessionsTable = $this->table();
        $historyTable = $this->historyTable();
        $safeUserAgent = $this->normalizeUserAgent($userAgent);

        return $this->database->transaction(
            function (Connection $connection) use (
                $sessionsTable,
                $historyTable,
                $sessionId,
                $previousTokenHash,
                $newTokenHash,
                $newAccessTokenHash,
                $newExpiresAt,
                $ipAddress,
                $safeUserAgent,
            ): bool {
                $now = time();
                $nowSql = gmdate('Y-m-d H:i:s', $now);

                $currentQuery = $connection->table($sessionsTable)
                    ->where('session_id', $sessionId)
                    ->where('token_hash', $previousTokenHash)
                    ->whereNull('revoked_at')
                    ->where('expires_at', '>', $nowSql);

                if ($this->requireAbsoluteExpiry) {
                    $currentQuery->whereNotNull('absolute_expires_at')
                        ->where('absolute_expires_at', '>', $nowSql);
                } else {
                    $currentQuery->where(static function ($query) use ($nowSql): void {
                        $query->whereNull('absolute_expires_at')
                            ->orWhere('absolute_expires_at', '>', $nowSql);
                    });
                }

                if ($connection->getDriverName() !== 'sqlite') {
                    $currentQuery->lockForUpdate();
                }

                $current = $currentQuery->first();

                if (! $current instanceof stdClass) {
                    return false;
                }

                $currentGeneration = (int) ($current->generation ?? 1);
                $absoluteExpiresAt = $this->toTimestamp($current->absolute_expires_at ?? null);
                $effectiveExpiresAt = $absoluteExpiresAt !== null ? min($newExpiresAt, $absoluteExpiresAt) : $newExpiresAt;

                if ($effectiveExpiresAt <= $now) {
                    return false;
                }

                $updated = $connection->table($sessionsTable)
                    ->where('session_id', $sessionId)
                    ->where('token_hash', $previousTokenHash)
                    ->where('generation', $currentGeneration)
                    ->whereNull('revoked_at')
                    ->update([
                        'previous_token_hash' => $previousTokenHash,
                        'rotated_at' => $nowSql,
                        'token_hash' => $newTokenHash,
                        'access_token_hash' => $newAccessTokenHash,
                        'expires_at' => gmdate('Y-m-d H:i:s', $effectiveExpiresAt),
                        'generation' => $currentGeneration + 1,
                        'last_used_at' => $nowSql,
                        'ip_address' => $ipAddress,
                        'user_agent' => $safeUserAgent,
                        'updated_at' => $nowSql,
                    ]);

                if ($updated !== 1) {
                    return false;
                }

                $historyExpiresAt = $absoluteExpiresAt ?? $effectiveExpiresAt;
                $connection->table($historyTable)->insert([
                    'session_id' => $sessionId,
                    'user_id' => $current->user_id,
                    'token_hash' => $previousTokenHash,
                    'generation' => $currentGeneration,
                    'consumed_at' => $nowSql,
                    'expires_at' => gmdate('Y-m-d H:i:s', $historyExpiresAt),
                ]);

                return true;
            },
        );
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
            ->where(static function ($query) use ($now): void {
                $query->whereNull('absolute_expires_at')
                    ->orWhere('absolute_expires_at', '>', $now);
            })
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
            ->where(static function ($query) use ($now): void {
                $query->whereNull('absolute_expires_at')
                    ->orWhere('absolute_expires_at', '>', $now);
            })
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->first();

        return $row instanceof stdClass ? $this->toRecord($row) : null;
    }

    public function pruneExpiredOrRevoked(int $retentionDays = 30): int
    {
        $this->database->boot();
        $cutoff = gmdate('Y-m-d H:i:s', time() - (max(0, $retentionDays) * 86400));

        $prunedHistory = $this->database->connection()
            ->table($this->historyTable())
            ->where('expires_at', '<=', $cutoff)
            ->delete();

        $prunedSessions = $this->database->connection()
            ->table($this->table())
            ->where(static function ($query) use ($cutoff): void {
                $query->where(static function ($sub) use ($cutoff): void {
                    $sub->whereNotNull('revoked_at')
                        ->where('revoked_at', '<=', $cutoff);
                })->orWhere('expires_at', '<=', $cutoff)
                    ->orWhere(static function ($sub) use ($cutoff): void {
                        $sub->whereNotNull('absolute_expires_at')
                            ->where('absolute_expires_at', '<=', $cutoff);
                    });
            })
            ->delete();

        return $prunedSessions + $prunedHistory;
    }

    private function table(): string
    {
        return $this->database->table(SchemaResolver::CREDENTIALS, 'refresh_sessions');
    }

    private function historyTable(): string
    {
        return $this->database->table(SchemaResolver::CREDENTIALS, 'refresh_token_history');
    }

    private function usersTable(): string
    {
        return $this->database->table(SchemaResolver::CREDENTIALS, 'users');
    }

    private function normalizeUserAgent(?string $userAgent): ?string
    {
        if ($userAgent === null) {
            return null;
        }

        $trimmed = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $userAgent) ?? $userAgent);

        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, 512);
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
            absoluteExpiresAt: $this->toTimestamp($row->absolute_expires_at ?? null),
            generation: (int) ($row->generation ?? 1),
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
