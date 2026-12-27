<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Modules\Auth\RefreshTokens\RefreshTokenService;
use Larapix\Core\Contracts\PasswordHasherInterface;

/**
 * Verifies the user's current password, updates the hash, and immediately
 * revokes all active refresh token sessions (OWASP session invalidation).
 */
final class ChangePasswordService
{
    public function __construct(
        private readonly UserCredentialsProviderInterface $credentialsProvider,
        private readonly PasswordHasherInterface $hasher,
        private readonly RefreshTokenService $refreshTokens,
    ) {}

    public function change(int|string $userId, string $currentPassword, string $newPassword): int
    {
        $credentials = $this->credentialsProvider->findCredentialsById($userId);

        if ($credentials === null || ! $this->hasher->verify($currentPassword, $credentials->passwordHash)) {
            throw InvalidCredentialsException::invalid();
        }

        if (! $credentials->isActive) {
            throw InvalidCredentialsException::inactive();
        }

        $this->credentialsProvider->updatePasswordHash($credentials->id, $this->hasher->hash($newPassword));

        return $this->refreshTokens->logoutAll($credentials->id);
    }
}
