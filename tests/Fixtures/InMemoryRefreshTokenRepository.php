<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Modules\Auth\RefreshTokens\RefreshTokenRecord;
use App\Modules\Auth\RefreshTokens\RefreshTokenRepositoryInterface;
use App\Modules\Auth\UserCredentialsProviderInterface;

final class InMemoryRefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    private int $nextId = 1;

    /**
     * @var array<int, array{
     *     id: int,
     *     user_id: int|string,
     *     session_id: string,
     *     token_hash: string,
     *     previous_token_hash: ?string,
     *     rotated_at: ?int,
     *     access_token_hash: string,
     *     expires_at: int,
     *     last_used_at: ?int,
     *     revoked_at: ?int,
     *     ip_address: ?string,
     *     user_agent: ?string,
     *     created_at: int
     * }>
     */
    private array $rows = [];

    public function __construct(
        private readonly ?UserCredentialsProviderInterface $users = null,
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
        $id = $this->nextId++;
        $this->rows[$id] = [
            'id' => $id,
            'user_id' => $userId,
            'session_id' => $sessionId,
            'token_hash' => $tokenHash,
            'previous_token_hash' => null,
            'rotated_at' => null,
            'access_token_hash' => $accessTokenHash,
            'expires_at' => $expiresAt,
            'last_used_at' => null,
            'revoked_at' => null,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'created_at' => time(),
        ];

        return $this->toRecord($this->rows[$id]);
    }

    public function findByTokenHash(string $tokenHash): ?RefreshTokenRecord
    {
        foreach ($this->rows as $row) {
            if ($row['token_hash'] === $tokenHash) {
                return $this->toRecord($row);
            }
        }

        return null;
    }

    public function findByPreviousTokenHash(string $tokenHash): ?RefreshTokenRecord
    {
        foreach ($this->rows as $row) {
            if ($row['previous_token_hash'] === $tokenHash) {
                return $this->toRecord($row);
            }
        }

        return null;
    }

    public function findActiveByAccessToken(
        string $sessionId,
        int|string $userId,
        string $accessTokenHash,
    ): ?RefreshTokenRecord {
        $now = time();

        foreach ($this->rows as $row) {
            if (
                $row['session_id'] === $sessionId
                && (string) $row['user_id'] === (string) $userId
                && $row['access_token_hash'] === $accessTokenHash
                && $row['revoked_at'] === null
                && $row['expires_at'] > $now
            ) {
                if ($this->users !== null) {
                    $credentials = $this->users->findCredentialsById($userId);

                    if ($credentials === null || ! $credentials->isActive) {
                        return null;
                    }
                }

                return $this->toRecord($row);
            }
        }

        return null;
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
        $now = time();

        foreach ($this->rows as $id => $row) {
            if (
                $row['session_id'] === $sessionId
                && $row['token_hash'] === $previousTokenHash
                && $row['revoked_at'] === null
                && $row['expires_at'] > $now
            ) {
                $this->rows[$id]['previous_token_hash'] = $previousTokenHash;
                $this->rows[$id]['rotated_at'] = $now;
                $this->rows[$id]['token_hash'] = $newTokenHash;
                $this->rows[$id]['access_token_hash'] = $newAccessTokenHash;
                $this->rows[$id]['expires_at'] = $newExpiresAt;
                $this->rows[$id]['last_used_at'] = $now;
                $this->rows[$id]['ip_address'] = $ipAddress;
                $this->rows[$id]['user_agent'] = $userAgent;

                return true;
            }
        }

        return false;
    }

    public function revokeBySessionId(string $sessionId, int|string|null $userId = null): bool
    {
        foreach ($this->rows as $id => $row) {
            if (
                $row['session_id'] === $sessionId
                && ($userId === null || (string) $row['user_id'] === (string) $userId)
                && $row['revoked_at'] === null
            ) {
                $this->rows[$id]['revoked_at'] = time();

                return true;
            }
        }

        return false;
    }

    public function revokeByAccessToken(string $sessionId, int|string $userId, string $accessTokenHash): bool
    {
        foreach ($this->rows as $id => $row) {
            if (
                $row['session_id'] === $sessionId
                && (string) $row['user_id'] === (string) $userId
                && $row['access_token_hash'] === $accessTokenHash
                && $row['revoked_at'] === null
            ) {
                $this->rows[$id]['revoked_at'] = time();

                return true;
            }
        }

        return false;
    }

    public function revokeAllForUser(int|string $userId): int
    {
        $count = 0;
        $now = time();

        foreach ($this->rows as $id => $row) {
            if ((string) $row['user_id'] === (string) $userId && $row['revoked_at'] === null) {
                $this->rows[$id]['revoked_at'] = $now;
                $count++;
            }
        }

        return $count;
    }

    public function countActiveForUser(int|string $userId): int
    {
        $count = 0;
        $now = time();

        foreach ($this->rows as $row) {
            if (
                (string) $row['user_id'] === (string) $userId
                && $row['revoked_at'] === null
                && $row['expires_at'] > $now
            ) {
                $count++;
            }
        }

        return $count;
    }

    public function findOldestActiveForUser(int|string $userId): ?RefreshTokenRecord
    {
        $now = time();
        $oldest = null;

        foreach ($this->rows as $row) {
            if (
                (string) $row['user_id'] === (string) $userId
                && $row['revoked_at'] === null
                && $row['expires_at'] > $now
            ) {
                if ($oldest === null || $row['id'] < $oldest['id']) {
                    $oldest = $row;
                }
            }
        }

        return $oldest !== null ? $this->toRecord($oldest) : null;
    }

    public function pruneExpiredOrRevoked(int $retentionDays = 30): int
    {
        $cutoff = time() - (max(0, $retentionDays) * 86400);
        $pruned = 0;

        foreach ($this->rows as $id => $row) {
            $isOldRevoked = $row['revoked_at'] !== null && $row['revoked_at'] <= $cutoff;
            $isOldExpired = $row['expires_at'] <= $cutoff;

            if ($isOldRevoked || $isOldExpired) {
                unset($this->rows[$id]);
                $pruned++;
            }
        }

        return $pruned;
    }

    /**
     * Test helper to deterministically advance rotation age past the reuse grace window.
     */
    public function backdateRotatedAt(string $previousTokenHash, int $secondsAgo): void
    {
        foreach ($this->rows as $id => $row) {
            if ($row['previous_token_hash'] === $previousTokenHash) {
                $this->rows[$id]['rotated_at'] = time() - $secondsAgo;
            }
        }
    }

    /**
     * @param  array{
     *     id: int,
     *     user_id: int|string,
     *     session_id: string,
     *     token_hash: string,
     *     previous_token_hash: ?string,
     *     rotated_at: ?int,
     *     access_token_hash: string,
     *     expires_at: int,
     *     last_used_at: ?int,
     *     revoked_at: ?int,
     *     ip_address: ?string,
     *     user_agent: ?string,
     *     created_at: int
     * }  $row
     */
    private function toRecord(array $row): RefreshTokenRecord
    {
        return new RefreshTokenRecord(
            id: $row['id'],
            userId: $row['user_id'],
            sessionId: $row['session_id'],
            tokenHash: $row['token_hash'],
            accessTokenHash: $row['access_token_hash'],
            expiresAt: $row['expires_at'],
            previousTokenHash: $row['previous_token_hash'],
            rotatedAt: $row['rotated_at'],
            lastUsedAt: $row['last_used_at'],
            revokedAt: $row['revoked_at'],
            ipAddress: $row['ip_address'],
            userAgent: $row['user_agent'],
        );
    }
}
