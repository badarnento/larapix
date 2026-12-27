<?php

declare(strict_types=1);

namespace App\Modules\Auth;

interface TokenIssuerInterface
{
    public function issue(AuthIdentity $identity, ?string $sessionId = null): IssuedToken;

    public function verify(string $token): AuthIdentity;

    /**
     * Verifies cryptographic signature, issuer, and audience while ignoring token expiration.
     * Used strictly by logout so an expired Bearer token can still revoke its exact session.
     *
     * @return ?array{user_id: int|string, session_id: string}
     */
    public function decodeSessionIgnoringExpiry(string $token): ?array;
}
