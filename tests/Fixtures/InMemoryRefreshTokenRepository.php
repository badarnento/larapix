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
     *     absolute_expires_at: ?int,
     *     generation: int,
     *     last_used_at: ?int,
     *     revoked_at: ?int,
     *     ip_address: ?string,
     *     user_agent: ?string,
     *     created_at: int
     * }>
     */
    private array $rows = [];

    /**
     * @var array<string, array{session_id: string, user_id: int|string, generation: int, consumed_at: int, expires_at: int}>
     */
    private array $history = [];

    public function __construct(
        private readonly ?UserCredentialsProviderInterface $users = null,
        private readonly bool $requireAbsoluteExpiry = false,
    ) {}

    public function lockUser(int|string $userId): void {}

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
        $id = $this->nextId++;
        $effectiveExpiresAt = $absoluteExpiresAt !== null ? min($expiresAt, $absoluteExpiresAt) : $expiresAt;
        $safeUserAgent = $this->normalizeUserAgent($userAgent);
        $this->rows[$id] = [
            'id' => $id,
            'user_id' => $userId,
            'session_id' => $sessionId,
            'token_hash' => $tokenHash,
            'previous_token_hash' => null,
            'rotated_at' => null,
            'access_token_hash' => $accessTokenHash,
            'expires_at' => $effectiveExpiresAt,
            'absolute_expires_at' => $absoluteExpiresAt,
            'generation' => 1,
            'last_used_at' => null,
            'revoked_at' => null,
            'ip_address' => $ipAddress,
            'user_agent' => $safeUserAgent,
            'created_at' => time(),
        ];

        return $this->toRecord($this->rows[$id]);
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
        $limit = max(1, $maxSessions);

        while ($this->countActiveForUser($userId) >= $limit) {
            $oldest = $this->findOldestActiveForUser($userId);

            if ($oldest === null) {
                break;
            }

            $this->revokeBySessionId($oldest->sessionId, $userId);
        }

        return $this->create(
            userId: $userId,
            sessionId: $sessionId,
            tokenHash: $tokenHash,
            accessTokenHash: $accessTokenHash,
            expiresAt: $expiresAt,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
            absoluteExpiresAt: $absoluteExpiresAt,
        );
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

    public function findByHistoricalTokenHash(string $tokenHash): ?array
    {
        if (! isset($this->history[$tokenHash])) {
            return null;
        }

        $entry = $this->history[$tokenHash];

        foreach ($this->rows as $row) {
            if ($row['session_id'] === $entry['session_id']) {
                return [
                    'session' => $this->toRecord($row),
                    'generation' => $entry['generation'],
                    'consumed_at' => $entry['consumed_at'],
                ];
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
            if ($this->requireAbsoluteExpiry && $row['absolute_expires_at'] === null) {
                continue;
            }

            $effectiveExpiry = $row['absolute_expires_at'] !== null
                ? min($row['expires_at'], $row['absolute_expires_at'])
                : $row['expires_at'];

            if (
                $row['session_id'] === $sessionId
                && (string) $row['user_id'] === (string) $userId
                && $row['access_token_hash'] === $accessTokenHash
                && $row['revoked_at'] === null
                && $effectiveExpiry > $now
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
            if ($this->requireAbsoluteExpiry && $row['absolute_expires_at'] === null) {
                continue;
            }

            $effectiveCurrentExpiry = $row['absolute_expires_at'] !== null
                ? min($row['expires_at'], $row['absolute_expires_at'])
                : $row['expires_at'];

            if (
                $row['session_id'] === $sessionId
                && $row['token_hash'] === $previousTokenHash
                && $row['revoked_at'] === null
                && $effectiveCurrentExpiry > $now
            ) {
                $effectiveNextExpiry = $row['absolute_expires_at'] !== null
                    ? min($newExpiresAt, $row['absolute_expires_at'])
                    : $newExpiresAt;

                if ($effectiveNextExpiry <= $now) {
                    return false;
                }

                $consumedGeneration = $row['generation'];
                $this->rows[$id]['previous_token_hash'] = $previousTokenHash;
                $this->rows[$id]['rotated_at'] = $now;
                $this->rows[$id]['token_hash'] = $newTokenHash;
                $this->rows[$id]['access_token_hash'] = $newAccessTokenHash;
                $this->rows[$id]['expires_at'] = $effectiveNextExpiry;
                $this->rows[$id]['generation'] = $consumedGeneration + 1;
                $this->rows[$id]['last_used_at'] = $now;
                $this->rows[$id]['ip_address'] = $ipAddress;
                $this->rows[$id]['user_agent'] = $this->normalizeUserAgent($userAgent);

                $this->history[$previousTokenHash] = [
                    'session_id' => $sessionId,
                    'user_id' => $row['user_id'],
                    'generation' => $consumedGeneration,
                    'consumed_at' => $now,
                    'expires_at' => $row['absolute_expires_at'] ?? $effectiveNextExpiry,
                ];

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
            if ($this->requireAbsoluteExpiry && $row['absolute_expires_at'] === null) {
                continue;
            }

            $effectiveExpiry = $row['absolute_expires_at'] !== null
                ? min($row['expires_at'], $row['absolute_expires_at'])
                : $row['expires_at'];

            if (
                (string) $row['user_id'] === (string) $userId
                && $row['revoked_at'] === null
                && $effectiveExpiry > $now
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
            if ($this->requireAbsoluteExpiry && $row['absolute_expires_at'] === null) {
                continue;
            }

            $effectiveExpiry = $row['absolute_expires_at'] !== null
                ? min($row['expires_at'], $row['absolute_expires_at'])
                : $row['expires_at'];

            if (
                (string) $row['user_id'] === (string) $userId
                && $row['revoked_at'] === null
                && $effectiveExpiry > $now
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

        foreach ($this->history as $hash => $entry) {
            if ($entry['expires_at'] <= $cutoff) {
                unset($this->history[$hash]);
                $pruned++;
            }
        }

        foreach ($this->rows as $id => $row) {
            $isOldRevoked = $row['revoked_at'] !== null && $row['revoked_at'] <= $cutoff;
            $isOldExpired = $row['expires_at'] <= $cutoff
                || ($row['absolute_expires_at'] !== null && $row['absolute_expires_at'] <= $cutoff);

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
        $targetTime = time() - $secondsAgo;

        foreach ($this->rows as $id => $row) {
            if ($row['previous_token_hash'] === $previousTokenHash) {
                $this->rows[$id]['rotated_at'] = $targetTime;
            }
        }

        if (isset($this->history[$previousTokenHash])) {
            $this->history[$previousTokenHash]['consumed_at'] = $targetTime;
        }
    }

    /**
     * Test helper to deterministically backdate a session's idle or absolute expiry.
     */
    public function expireSession(string $sessionId, ?int $expiresAt = null, ?int $absoluteExpiresAt = null): void
    {
        foreach ($this->rows as $id => $row) {
            if ($row['session_id'] === $sessionId) {
                if ($expiresAt !== null) {
                    $this->rows[$id]['expires_at'] = $expiresAt;
                }
                if ($absoluteExpiresAt !== null) {
                    $this->rows[$id]['absolute_expires_at'] = $absoluteExpiresAt;
                }
            }
        }
    }

    private function normalizeUserAgent(?string $userAgent): ?string
    {
        if ($userAgent === null) {
            return null;
        }

        $trimmed = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $userAgent) ?? $userAgent);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 512);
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
     *     absolute_expires_at: ?int,
     *     generation: int,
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
            absoluteExpiresAt: $row['absolute_expires_at'],
            generation: $row['generation'],
        );
    }
}
