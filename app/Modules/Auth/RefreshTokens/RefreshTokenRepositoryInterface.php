<?php

declare(strict_types=1);

namespace App\Modules\Auth\RefreshTokens;

interface RefreshTokenRepositoryInterface
{
    /**
     * Acquires a transaction-scoped per-user lock to serialize session issuance
     * against concurrent password changes, role updates, and account deactivation.
     */
    public function lockUser(int|string $userId): void;

    public function create(
        int|string $userId,
        string $sessionId,
        string $tokenHash,
        string $accessTokenHash,
        int $expiresAt,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?int $absoluteExpiresAt = null,
    ): RefreshTokenRecord;

    /**
     * Atomically enforces the per-user concurrent session limit (evicting oldest active
     * sessions as needed) and inserts the new session row under a serialized user lock.
     */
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
    ): RefreshTokenRecord;

    public function findByTokenHash(string $tokenHash): ?RefreshTokenRecord;

    public function findByPreviousTokenHash(string $tokenHash): ?RefreshTokenRecord;

    /**
     * Looks up a previously consumed refresh token hash across the entire session family history.
     *
     * @return array{session: RefreshTokenRecord, generation: int, consumed_at: int}|null
     */
    public function findByHistoricalTokenHash(string $tokenHash): ?array;

    /**
     * Validates an active, unrevoked session bound to the exact access token hash
     * and confirms the owning user is active.
     */
    public function findActiveByAccessToken(
        string $sessionId,
        int|string $userId,
        string $accessTokenHash,
    ): ?RefreshTokenRecord;

    /**
     * Atomically rotates the session row via Compare-and-Swap and records the consumed
     * token hash in refresh_token_history inside the same transaction.
     */
    public function rotateInPlace(
        string $sessionId,
        string $previousTokenHash,
        string $newTokenHash,
        string $newAccessTokenHash,
        int $newExpiresAt,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): bool;

    public function revokeBySessionId(string $sessionId, int|string|null $userId = null): bool;

    public function revokeByAccessToken(string $sessionId, int|string $userId, string $accessTokenHash): bool;

    public function revokeAllForUser(int|string $userId): int;

    public function countActiveForUser(int|string $userId): int;

    public function findOldestActiveForUser(int|string $userId): ?RefreshTokenRecord;

    /**
     * Deletes expired or revoked refresh sessions and expired token history rows.
     */
    public function pruneExpiredOrRevoked(int $retentionDays = 30): int;
}
