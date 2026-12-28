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
        $this->refreshTokens->lockUser($userId);
        $revoked = $this->refreshTokens->revokeAllForUser($userId);
        $this->invalidatePendingOtps($userId, $email);

        return $revoked;
    }

    public function invalidateUsers(array $userIds): int
    {
        $uniqueIds = array_values(array_unique($userIds, SORT_REGULAR));
        usort($uniqueIds, static fn(int|string $a, int|string $b): int => strcmp((string) $a, (string) $b));

        $total = 0;

        foreach ($uniqueIds as $userId) {
            $total += $this->invalidateUser($userId);
        }

        return $total;
    }

    public function invalidatePendingOtps(int|string $userId, ?string $email = null): void
    {
        $this->otps->deleteByUserId($userId);

        $resolvedEmail = $email;

        if ($resolvedEmail === null && $this->credentialsProvider !== null) {
            $resolvedEmail = $this->credentialsProvider->findCredentialsById($userId)?->email;
        }

        if ($resolvedEmail !== null && trim($resolvedEmail) !== '') {
            $this->otps->deleteByEmailHash(hash('sha256', strtolower(trim($resolvedEmail))));
        }
    }
}
