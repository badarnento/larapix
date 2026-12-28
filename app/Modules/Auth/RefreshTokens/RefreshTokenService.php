<?php

declare(strict_types=1);

namespace App\Modules\Auth\RefreshTokens;

use App\Modules\Auth\AuthIdentity;
use App\Modules\Auth\InvalidCredentialsException;
use App\Modules\Auth\IssuedToken;
use App\Modules\Auth\Otp\OtpRepositoryInterface;
use App\Modules\Auth\RbacRepositoryInterface;
use App\Modules\Auth\TokenIssuerInterface;
use App\Modules\Auth\UserCredentialsProviderInterface;
use Larapix\Core\Application\Uuid;
use Psr\Log\LoggerInterface;

/**
 * DB-backed refresh session lifecycle with in-place CAS rotation, full-family token history
 * replay detection, bounded absolute session lifetime, atomic concurrent session limit,
 * stateful access-token binding, and expired-Bearer logout.
 */
final class RefreshTokenService
{
    public const MIN_ABSOLUTE_LIFETIME_SECONDS = 60;

    public function __construct(
        private readonly RefreshTokenRepositoryInterface $refreshTokens,
        private readonly UserCredentialsProviderInterface $credentialsProvider,
        private readonly RbacRepositoryInterface $rbac,
        private readonly TokenIssuerInterface $tokens,
        private readonly LoggerInterface $logger,
        private readonly int $ttlSeconds = 1209600,
        private readonly int $maxSessions = 2,
        private readonly int $reuseGraceSeconds = 0,
        private readonly int $maxLifetimeSeconds = 2592000,
        private readonly ?OtpRepositoryInterface $otps = null,
        private readonly bool $requireAbsoluteExpiry = false,
    ) {}

    public function lockUser(int|string $userId): void
    {
        $this->refreshTokens->lockUser($userId);
    }

    public function createSession(
        AuthIdentity $identity,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): IssuedToken {
        $now = time();
        $ttl = max(300, $this->ttlSeconds);
        $maxSessions = max(1, $this->maxSessions);
        $absoluteExpiresAt = $this->maxLifetimeSeconds > 0
            ? $now + $this->maxLifetimeSeconds
            : null;
        $idleExpiresAt = $now + $ttl;
        $effectiveExpiresAt = $absoluteExpiresAt !== null ? min($idleExpiresAt, $absoluteExpiresAt) : $idleExpiresAt;

        $sessionId = Uuid::generate();
        $accessToken = $this->tokens->issue($identity, $sessionId);
        $plainRefreshToken = bin2hex(random_bytes(32));

        $this->refreshTokens->createWithSessionLimit(
            userId: $identity->id,
            maxSessions: $maxSessions,
            sessionId: $sessionId,
            tokenHash: hash('sha256', $plainRefreshToken),
            accessTokenHash: hash('sha256', $accessToken->accessToken),
            expiresAt: $effectiveExpiresAt,
            absoluteExpiresAt: $absoluteExpiresAt,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
        );

        return $accessToken
            ->withSessionId($sessionId)
            ->withRefreshToken($plainRefreshToken, max(1, $effectiveExpiresAt - $now))
            ->withUser($identity);
    }

    public function refresh(string $plainToken, ?string $ipAddress = null, ?string $userAgent = null): IssuedToken
    {
        $trimmed = trim($plainToken);

        if ($trimmed === '') {
            throw InvalidRefreshTokenException::notFound();
        }

        $now = time();
        $tokenHash = hash('sha256', $trimmed);
        $record = $this->refreshTokens->findByTokenHash($tokenHash);

        if ($record === null) {
            $this->handleHistoricalOrPreviousReplay($tokenHash, $now, $ipAddress);
        }

        if ($record->isRevoked()) {
            throw InvalidRefreshTokenException::notFound();
        }

        if ($record->isExpired($now) || ($this->requireAbsoluteExpiry && $record->absoluteExpiresAt === null)) {
            $this->refreshTokens->revokeBySessionId($record->sessionId, $record->userId);

            throw InvalidRefreshTokenException::expired();
        }

        $credentials = $this->credentialsProvider->findCredentialsById($record->userId);

        if ($credentials === null || ! $credentials->isActive) {
            $this->refreshTokens->revokeBySessionId($record->sessionId, $record->userId);

            throw InvalidCredentialsException::inactive();
        }

        $identity = new AuthIdentity(
            id: $credentials->id,
            email: $credentials->email,
            name: $credentials->name,
            roles: $this->rbac->getRolesForUser($credentials->id),
            permissions: $this->rbac->getPermissionsForUser($credentials->id),
        );

        $ttl = max(300, $this->ttlSeconds);
        $candidateExpiry = $now + $ttl;
        $nextExpiresAt = $record->absoluteExpiresAt !== null
            ? min($candidateExpiry, $record->absoluteExpiresAt)
            : $candidateExpiry;

        if ($nextExpiresAt <= $now) {
            $this->refreshTokens->revokeBySessionId($record->sessionId, $record->userId);

            throw InvalidRefreshTokenException::expired();
        }

        $nextAccessToken = $this->tokens->issue($identity, $record->sessionId);
        $nextPlainToken = bin2hex(random_bytes(32));

        $rotated = $this->refreshTokens->rotateInPlace(
            sessionId: $record->sessionId,
            previousTokenHash: $tokenHash,
            newTokenHash: hash('sha256', $nextPlainToken),
            newAccessTokenHash: hash('sha256', $nextAccessToken->accessToken),
            newExpiresAt: $nextExpiresAt,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
        );

        if (! $rotated) {
            if ($this->reuseGraceSeconds <= 0) {
                $this->refreshTokens->revokeBySessionId($record->sessionId, $record->userId);

                throw InvalidRefreshTokenException::reuseDetected();
            }

            // Concurrent rotation loser: never branch a second valid token
            throw InvalidRefreshTokenException::notFound();
        }

        return $nextAccessToken
            ->withSessionId($record->sessionId)
            ->withRefreshToken($nextPlainToken, max(1, $nextExpiresAt - $now));
    }

    /**
     * Revokes the current session using an (even expired) Bearer access token and/or a refresh token.
     */
    public function logout(?string $bearerToken = null, ?string $plainRefreshToken = null): bool
    {
        $revoked = false;

        if ($bearerToken !== null && trim($bearerToken) !== '') {
            $trimmedBearer = trim($bearerToken);
            $decoded = $this->tokens->decodeSessionIgnoringExpiry($trimmedBearer);

            if ($decoded !== null) {
                if ($this->refreshTokens->revokeByAccessToken(
                    $decoded['session_id'],
                    $decoded['user_id'],
                    hash('sha256', $trimmedBearer),
                )) {
                    $revoked = true;
                }
            }
        }

        if ($plainRefreshToken !== null && trim($plainRefreshToken) !== '') {
            $session = $this->refreshTokens->findByTokenHash(hash('sha256', trim($plainRefreshToken)));

            if ($session !== null && $this->refreshTokens->revokeBySessionId($session->sessionId, $session->userId)) {
                $revoked = true;
            }
        }

        return $revoked;
    }

    public function logoutAll(int|string $userId): int
    {
        return $this->refreshTokens->revokeAllForUser($userId);
    }

    public function prune(int $retentionDays = 30): int
    {
        $pruned = $this->refreshTokens->pruneExpiredOrRevoked(max(0, $retentionDays));

        if ($this->otps !== null) {
            $pruned += $this->otps->pruneExpired();
        }

        return $pruned;
    }

    private function handleHistoricalOrPreviousReplay(string $tokenHash, int $now, ?string $ipAddress): never
    {
        $historical = $this->refreshTokens->findByHistoricalTokenHash($tokenHash);

        if ($historical !== null) {
            $session = $historical['session'];

            if ($session->isRevoked() || $session->isExpired($now)) {
                throw InvalidRefreshTokenException::notFound();
            }

            $isImmediatelyPrevious = $historical['generation'] === ($session->generation - 1);
            $elapsed = max(0, $now - $historical['consumed_at']);

            if ($this->reuseGraceSeconds > 0 && $isImmediatelyPrevious && $elapsed <= $this->reuseGraceSeconds) {
                // Opt-in concurrency grace window: reject without branching or killing the winning session
                throw InvalidRefreshTokenException::notFound();
            }

            $this->refreshTokens->revokeBySessionId($session->sessionId, $session->userId);

            $this->logger->warning('Historical refresh token replay detected; session revoked.', [
                'user_id' => $session->userId,
                'session_id' => $session->sessionId,
                'replayed_generation' => $historical['generation'],
                'current_generation' => $session->generation,
                'elapsed_seconds' => $elapsed,
                'ip_address' => $ipAddress,
            ]);

            throw InvalidRefreshTokenException::reuseDetected();
        }

        $reused = $this->refreshTokens->findByPreviousTokenHash($tokenHash);

        if ($reused !== null && ! $reused->isRevoked() && ! $reused->isExpired($now)) {
            $elapsed = max(0, $now - ($reused->rotatedAt ?? 0));

            if ($this->reuseGraceSeconds <= 0 || $elapsed > $this->reuseGraceSeconds) {
                $this->refreshTokens->revokeBySessionId($reused->sessionId, $reused->userId);

                $this->logger->warning('Refresh token reuse detected past grace window; session revoked.', [
                    'user_id' => $reused->userId,
                    'session_id' => $reused->sessionId,
                    'elapsed_seconds' => $elapsed,
                    'ip_address' => $ipAddress,
                ]);

                throw InvalidRefreshTokenException::reuseDetected();
            }
        }

        throw InvalidRefreshTokenException::notFound();
    }
}
