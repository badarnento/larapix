<?php

declare(strict_types=1);

namespace App\Modules\User;

use App\Modules\Auth\RbacRepositoryInterface;
use Larapix\Core\Contracts\PasswordHasherInterface;

final class UserService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly PasswordHasherInterface $hasher,
        private readonly ?RbacRepositoryInterface $rbac = null,
        private readonly string $defaultRole = 'user',
    ) {}

    /**
     * @return list<UserEntity>
     */
    public function list(int $limit = 50, int $offset = 0): array
    {
        return $this->users->list(max(1, min(100, $limit)), max(0, $offset));
    }

    /**
     * @return array{items: list<UserEntity>, total: int}
     */
    public function paginate(int $limit = 20, int $offset = 0): array
    {
        return [
            'items' => $this->list($limit, $offset),
            'total' => $this->users->count(),
        ];
    }

    public function get(int $id): UserEntity
    {
        $entity = $this->users->findById($id);

        if ($entity === null) {
            throw UserNotFoundException::forId($id);
        }

        return $entity;
    }

    public function create(string $name, string $email, string $password, bool $isActive = true): UserEntity
    {
        $normalizedEmail = strtolower(trim($email));

        $entity = $this->users->create(
            name: trim($name),
            email: $normalizedEmail,
            passwordHash: $this->hasher->hash($password),
            isActive: $isActive,
        );

        if ($this->rbac !== null && $this->defaultRole !== '') {
            $this->rbac->assignRoleToUser($entity->id, $this->defaultRole);
        }

        return $entity;
    }

    public function update(int $id, ?string $name = null, ?string $email = null, ?bool $isActive = null): UserEntity
    {
        $normalizedEmail = $email !== null ? strtolower(trim($email)) : null;

        $updated = $this->users->update(
            id: $id,
            name: $name !== null ? trim($name) : null,
            email: $normalizedEmail,
            isActive: $isActive,
        );

        if ($updated === null) {
            throw UserNotFoundException::forId($id);
        }

        return $updated;
    }

    public function delete(int $id): void
    {
        if (! $this->users->delete($id)) {
            throw UserNotFoundException::forId($id);
        }
    }
}
