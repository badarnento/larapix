<?php

declare(strict_types=1);

namespace App\Modules\Auth;

/**
 * Application-level contract for immediately invalidating a user's active sessions
 * and pending OTP challenges across module boundaries without coupling to Auth internals.
 */
interface UserSessionInvalidatorInterface
{
    public function invalidateUser(int|string $userId, ?string $email = null): int;

    /**
     * @param  list<int|string>  $userIds
     */
    public function invalidateUsers(array $userIds): int;

    /**
     * Purges pending OTP challenges bound to a user or email address (e.g. upon email change).
     */
    public function invalidatePendingOtps(int|string $userId, ?string $email = null): void;
}
