<?php

declare(strict_types=1);

namespace App\Modules\User;

interface UserRepositoryInterface
{
    public function findById(int $id): ?UserEntity;

    public function findByEmail(string $email): ?UserEntity;

    /**
     * @return list<UserEntity>
     */
    public function list(int $limit = 50, int $offset = 0): array;

    public function count(): int;

    /**
     * @throws EmailAlreadyTakenException
     */
    public function create(string $name, string $email, string $passwordHash, bool $isActive = true): UserEntity;

    /**
     * Loads and updates the target user in a single lookup.
     * Returns null when the user does not exist.
     *
     * @throws EmailAlreadyTakenException
     */
    public function update(int $id, ?string $name = null, ?string $email = null, ?bool $isActive = null): ?UserEntity;

    public function delete(int $id): bool;
}
