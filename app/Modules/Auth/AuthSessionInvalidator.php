<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Modules\Auth\Otp\OtpRepositoryInterface;
use App\Modules\Auth\RefreshTokens\RefreshTokenRepositoryInterface;

final class AuthSessionInvalidator implements UserSessionInvalidatorInterface
{
    public function __construct(
        private readonly RefreshTokenRepositoryInterface $refreshTokens,
        private readonly OtpRepositoryInterface $otps,
        private readonly ?UserCredentialsProviderInterface $credentialsProvider = null,
    ) {}

    public function invalidateUser(int|string $userId, ?string $email = null): int
    {
        $revoked = $this->refreshTokens->revokeAllForUser($userId);

        $resolvedEmail = $email;

        if ($resolvedEmail === null && $this->credentialsProvider !== null) {
            $resolvedEmail = $this->credentialsProvider->findCredentialsById($userId)?->email;
        }

        if ($resolvedEmail !== null && trim($resolvedEmail) !== '') {
            $this->otps->deleteByEmailHash(hash('sha256', strtolower(trim($resolvedEmail))));
        }

        return $revoked;
    }

    public function invalidateUsers(array $userIds): int
    {
        $total = 0;

        foreach (array_values(array_unique($userIds, SORT_REGULAR)) as $userId) {
            $total += $this->invalidateUser($userId);
        }

        return $total;
    }
}
