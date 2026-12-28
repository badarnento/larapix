<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Modules\Auth\RefreshTokens\RefreshTokenService;
use Closure;
use Larapix\Core\Contracts\PasswordHasherInterface;
use Larapix\Core\Contracts\TransactionManagerInterface;

/**
 * Verifies the user's current password, updates the hash, and atomically
 * revokes all active refresh sessions and pending OTP challenges (OWASP session invalidation).
 */
final class ChangePasswordService
{
    public function __construct(
        private readonly UserCredentialsProviderInterface $credentialsProvider,
        private readonly PasswordHasherInterface $hasher,
        private readonly RefreshTokenService $refreshTokens,
        private readonly ?UserSessionInvalidatorInterface $sessionInvalidator = null,
        private readonly ?TransactionManagerInterface $transactions = null,
    ) {}

    public function change(int|string $userId, string $currentPassword, string $newPassword): int
    {
        return $this->inTransaction(function () use ($userId, $currentPassword, $newPassword): int {
            $credentials = $this->credentialsProvider->findCredentialsById($userId);

            if ($credentials === null || ! $this->hasher->verify($currentPassword, $credentials->passwordHash)) {
                throw InvalidCredentialsException::invalid();
            }

            if (! $credentials->isActive) {
                throw InvalidCredentialsException::inactive();
            }

            $this->credentialsProvider->updatePasswordHash($credentials->id, $this->hasher->hash($newPassword));

            if ($this->sessionInvalidator !== null) {
                return $this->sessionInvalidator->invalidateUser($credentials->id, $credentials->email);
            }

            return $this->refreshTokens->logoutAll($credentials->id);
        });
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function inTransaction(Closure $callback): mixed
    {
        if ($this->transactions !== null) {
            return $this->transactions->runInTransaction($callback);
        }

        return $callback();
    }
}
