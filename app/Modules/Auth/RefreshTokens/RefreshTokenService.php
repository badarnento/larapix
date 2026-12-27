<?php

declare(strict_types=1);

namespace App\Modules\Auth\RefreshTokens;

use App\Modules\Auth\AuthIdentity;
use App\Modules\Auth\InvalidCredentialsException;
use App\Modules\Auth\IssuedToken;
use App\Modules\Auth\RbacRepositoryInterface;
use App\Modules\Auth\TokenIssuerInterface;
use App\Modules\Auth\UserCredentialsProviderInterface;
use Larapix\Core\Application\Uuid;
use Psr\Log\LoggerInterface;

/**
 * DB-backed refresh session lifecycle with in-place CAS rotation,
 * configurable concurrent session limit (evicting oldest), stateful access-token binding,
 * zero-Redis reuse detection with configurable grace window, and expired-Bearer logout.
 */
final class RefreshTokenService
{
    public function __construct(
        private readonly RefreshTokenRepositoryInterface $refreshTokens,
        private readonly UserCredentialsProviderInterface $credentialsProvider,
        private readonly RbacRepositoryInterface $rbac,
        private readonly TokenIssuerInterface $tokens,
        private readonly LoggerInterface $logger,
        private readonly int $ttlSeconds = 1209600,
        private readonly int $maxSessions = 2,
        private readonly int $reuseGraceSeconds = 30,
    ) {}

    public function createSession(
        AuthIdentity $identity,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): IssuedToken {
        $ttl = max(300, $this->ttlSeconds);
        $maxSessions = max(1, $this->maxSessions);

        // Enforce concurrent session limit: evict oldest active sessions before creating the new one
        while ($this->refreshTokens->countActiveForUser($identity->id) >= $maxSessions) {
            $oldest = $this->refreshTokens->findOldestActiveForUser($identity->id);

            if ($oldest === null) {
                break;
            }

            $this->refreshTokens->revokeBySessionId($oldest->sessionId, $identity->id);
        }

        $sessionId = Uuid::generate();
        $accessToken = $this->tokens->issue($identity, $sessionId);
        $plainRefreshToken = bin2hex(random_bytes(32));

        $this->refreshTokens->create(
            userId: $identity->id,
            sessionId: $sessionId,
            tokenHash: hash('sha256', $plainRefreshToken),
            accessTokenHash: hash('sha256', $accessToken->accessToken),
            expiresAt: time() + $ttl,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
        );

        return $accessToken
            ->withSessionId($sessionId)
            ->withRefreshToken($plainRefreshToken, $ttl)
            ->withUser($identity);
    }

    public function refresh(string $plainToken, ?string $ipAddress = null, ?string $userAgent = null): IssuedToken
    {
        $trimmed = trim($plainToken);

        if ($trimmed === '') {
            throw InvalidRefreshTokenException::notFound();
        }

        $tokenHash = hash('sha256', $trimmed);
        $record = $this->refreshTokens->findByTokenHash($tokenHash);

        if ($record === null) {
            $reused = $this->refreshTokens->findByPreviousTokenHash($tokenHash);

            if ($reused !== null) {
                $elapsed = time() - ($reused->rotatedAt ?? 0);

                if ($elapsed > max(0, $this->reuseGraceSeconds)) {
                    $this->refreshTokens->revokeBySessionId($reused->sessionId, $reused->userId);

                    $this->logger->warning('Refresh token reuse detected past grace window; session revoked.', [
                        'user_id' => $reused->userId,
                        'session_id' => $reused->sessionId,
                        'elapsed_seconds' => $elapsed,
                        'ip_address' => $ipAddress,
                    ]);

                    throw InvalidRefreshTokenException::reuseDetected();
                }

                // Inside grace window: treat as flaky network retry or parallel tab race, reject 401 without killing active session
                throw InvalidRefreshTokenException::notFound();
            }

            throw InvalidRefreshTokenException::notFound();
        }

        if ($record->isRevoked()) {
            throw InvalidRefreshTokenException::notFound();
        }

        if ($record->isExpired()) {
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
        $nextAccessToken = $this->tokens->issue($identity, $record->sessionId);
        $nextPlainToken = bin2hex(random_bytes(32));

        $rotated = $this->refreshTokens->rotateInPlace(
            sessionId: $record->sessionId,
            previousTokenHash: $tokenHash,
            newTokenHash: hash('sha256', $nextPlainToken),
            newAccessTokenHash: hash('sha256', $nextAccessToken->accessToken),
            newExpiresAt: time() + $ttl,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
        );

        if (! $rotated) {
            if ($this->reuseGraceSeconds <= 0) {
                $this->refreshTokens->revokeBySessionId($record->sessionId, $record->userId);

                throw InvalidRefreshTokenException::reuseDetected();
            }

            throw InvalidRefreshTokenException::notFound();
        }

        return $nextAccessToken
            ->withSessionId($record->sessionId)
            ->withRefreshToken($nextPlainToken, $ttl);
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
        return $this->refreshTokens->pruneExpiredOrRevoked(max(0, $retentionDays));
    }
}
