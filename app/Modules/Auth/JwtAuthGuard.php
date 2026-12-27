<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Modules\Auth\RefreshTokens\RefreshTokenRepositoryInterface;
use Larapix\Core\Application\Uuid;
use Larapix\Core\Contracts\AuthenticatableInterface;
use Larapix\Core\Contracts\AuthGuardInterface;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;

/**
 * Worker-safe JWT authentication guard with optional DB-backed instant revocation.
 *
 * When $statefulAccessToken is true (default), every Bearer JWT is also verified against
 * credentials.refresh_sessions (sid, user_id, sha256(token), revoked_at IS NULL, expires_at > NOW(),
 * user.is_active = true). Database errors propagate as 5xx so transient outages never force-logout clients.
 */
final class JwtAuthGuard implements AuthGuardInterface
{
    private ?AuthenticatableInterface $user = null;

    public function __construct(
        private readonly TokenIssuerInterface $tokens,
        private readonly RequestContext $context,
        private readonly ?RefreshTokenRepositoryInterface $sessions = null,
        private readonly bool $statefulAccessToken = true,
    ) {}

    public function authenticate(Request $request): ?AuthenticatableInterface
    {
        $this->user = null;
        $this->context->setUser(null);

        $token = $request->bearerToken();

        if ($token === null || trim($token) === '') {
            return null;
        }

        try {
            $identity = $this->tokens->verify($token);
        } catch (InvalidTokenException) {
            return null;
        }

        if ($this->statefulAccessToken && $this->sessions !== null) {
            $sessionId = $identity->claims['sid'] ?? null;

            if (! is_string($sessionId) || ! Uuid::isValid($sessionId)) {
                return null;
            }

            $session = $this->sessions->findActiveByAccessToken(
                sessionId: $sessionId,
                userId: $identity->id,
                accessTokenHash: hash('sha256', trim($token)),
            );

            if ($session === null) {
                return null;
            }
        }

        $this->user = $identity;
        $this->context->setUser($identity);

        return $identity;
    }

    public function user(): ?AuthenticatableInterface
    {
        return $this->user;
    }

    public function setUser(?AuthenticatableInterface $user): void
    {
        $this->user = $user;
        $this->context->setUser($user);
    }

    public function reset(): void
    {
        $this->user = null;
    }
}
