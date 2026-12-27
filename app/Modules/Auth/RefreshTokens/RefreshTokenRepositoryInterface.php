<?php

declare(strict_types=1);

namespace App\Modules\Auth\RefreshTokens;

interface RefreshTokenRepositoryInterface
{
    public function create(
        int|string $userId,
        string $sessionId,
        string $tokenHash,
        string $accessTokenHash,
        int $expiresAt,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): RefreshTokenRecord;

    public function findByTokenHash(string $tokenHash): ?RefreshTokenRecord;

    public function findByPreviousTokenHash(string $tokenHash): ?RefreshTokenRecord;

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
     * In-place Compare-and-Swap rotation on the existing session row.
     * Moves token_hash -> previous_token_hash, sets rotated_at = NOW(), and installs
     * the new refresh & access token hashes atomically.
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
     * Deletes expired or revoked refresh sessions older than the retention window.
     */
    public function pruneExpiredOrRevoked(int $retentionDays = 30): int;
}
