<?php

declare(strict_types=1);

namespace App\Modules\Auth;

interface UserCredentialsProviderInterface
{
    public function findCredentialsByEmail(string $email): ?UserCredentials;

    public function findCredentialsById(int|string $id): ?UserCredentials;

    public function updatePasswordHash(int|string $id, string $passwordHash): bool;
}
