<?php

declare(strict_types=1);

namespace App\Modules\User;

use App\Modules\Auth\Rbac\AdminLockoutException;
use App\Modules\Auth\RbacRepositoryInterface;
use App\Modules\Auth\UserSessionInvalidatorInterface;
use Closure;
use Larapix\Core\Contracts\PasswordHasherInterface;
use Larapix\Core\Contracts\TransactionManagerInterface;

final class UserService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly PasswordHasherInterface $hasher,
        private readonly ?RbacRepositoryInterface $rbac = null,
        private readonly string $defaultRole = 'user',
        private readonly ?UserSessionInvalidatorInterface $sessionInvalidator = null,
        private readonly ?TransactionManagerInterface $transactions = null,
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
        return $this->inTransaction(function () use ($name, $email, $password, $isActive): UserEntity {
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
        });
    }

    public function update(
        int $id,
        ?string $name = null,
        ?string $email = null,
        ?bool $isActive = null,
        int|string|null $actorUserId = null,
    ): UserEntity {
        return $this->inTransaction(function () use ($id, $name, $email, $isActive, $actorUserId): UserEntity {
            if ($isActive === false) {
                $this->guardAgainstAdminLockout($id, $actorUserId, 'deactivate');
            }

            $normalizedEmail = $email !== null ? strtolower(trim($email)) : null;
            $previousEmail = $normalizedEmail !== null ? $this->users->findById($id)?->email : null;

            $updated = $this->users->update(
                id: $id,
                name: $name !== null ? trim($name) : null,
                email: $normalizedEmail,
                isActive: $isActive,
            );

            if ($updated === null) {
                throw UserNotFoundException::forId($id);
            }

            if ($isActive === false) {
                $this->sessionInvalidator?->invalidateUser($updated->id, $updated->email);
            }

            if ($previousEmail !== null && $previousEmail !== $updated->email) {
                $this->sessionInvalidator?->invalidatePendingOtps($updated->id, $previousEmail);
            }

            return $updated;
        });
    }

    public function delete(int $id, int|string|null $actorUserId = null): void
    {
        $this->inTransaction(function () use ($id, $actorUserId): void {
            // Acquire privilege-mutation lock FIRST so InnoDB REPEATABLE READ establishes
            // its snapshot only after waiting for any concurrent admin mutation.
            $this->guardAgainstAdminLockout($id, $actorUserId, 'delete');

            $existing = $this->users->findById($id);

            if ($existing === null) {
                throw UserNotFoundException::forId($id);
            }

            $this->sessionInvalidator?->invalidateUser($existing->id, $existing->email);

            if (! $this->users->delete($id)) {
                throw UserNotFoundException::forId($id);
            }
        });
    }

    private function guardAgainstAdminLockout(int $targetUserId, int|string|null $actorUserId, string $action): void
    {
        if ($actorUserId !== null && (string) $actorUserId === (string) $targetUserId) {
            throw AdminLockoutException::selfLockout($action);
        }

        if ($this->rbac === null) {
            return;
        }

        $this->rbac->lockPrivilegeMutation();
        $targetPermissions = $this->rbac->getPermissionsForUser($targetUserId);

        if (
            in_array('roles.manage', $targetPermissions, true)
            && $this->rbac->countActiveUsersWithPermission('roles.manage', excludingUserId: $targetUserId) === 0
        ) {
            throw AdminLockoutException::lastAdministrator();
        }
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
