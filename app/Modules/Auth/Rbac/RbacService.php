<?php

declare(strict_types=1);

namespace App\Modules\Auth\Rbac;

use App\Modules\Auth\AuthIdentity;
use App\Modules\Auth\RbacRepositoryInterface;
use App\Modules\Auth\UserCredentialsProviderInterface;
use App\Modules\Auth\UserSessionInvalidatorInterface;
use Closure;
use Larapix\Core\Contracts\TransactionManagerInterface;
use RuntimeException;

/**
 * Role and permission evaluation & management service.
 *
 * Uses short-lived JWT claims by default (zero extra DB queries per request)
 * and immediately revokes affected user sessions whenever role assignments or
 * role-permission mappings change, ensuring revoked privileges cannot survive
 * until JWT expiration.
 */
final class RbacService
{
    public function __construct(
        private readonly RbacRepositoryInterface $rbac,
        private readonly UserCredentialsProviderInterface $credentialsProvider,
        private readonly bool $freshLookup = false,
        private readonly ?UserSessionInvalidatorInterface $sessionInvalidator = null,
        private readonly ?TransactionManagerInterface $transactions = null,
    ) {}

    /**
     * @param  list<string>  $requiredRoles
     */
    public function hasAnyRole(AuthIdentity $identity, array $requiredRoles): bool
    {
        if ($requiredRoles === []) {
            return true;
        }

        $userRoles = $this->freshLookup
            ? $this->rbac->getRolesForUser($identity->id)
            : $identity->roles;

        foreach ($requiredRoles as $role) {
            if (in_array($role, $userRoles, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $requiredPermissions
     */
    public function hasAnyPermission(AuthIdentity $identity, array $requiredPermissions): bool
    {
        if ($requiredPermissions === []) {
            return true;
        }

        $userPermissions = $this->freshLookup
            ? $this->rbac->getPermissionsForUser($identity->id)
            : $identity->permissions;

        foreach ($requiredPermissions as $permission) {
            if (in_array($permission, $userPermissions, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<RoleDefinition>
     */
    public function listRoles(): array
    {
        return $this->rbac->listRoles();
    }

    /**
     * @param  list<string>  $roleSlugs
     * @return array{user_id: int|string, roles: list<string>, permissions: list<string>}
     */
    public function syncUserRoles(
        int|string $userId,
        array $roleSlugs,
        int|string|null $actorUserId = null,
    ): array {
        return $this->inTransaction(function () use ($userId, $roleSlugs, $actorUserId): array {
            $this->rbac->lockPrivilegeMutation();

            $credentials = $this->credentialsProvider->findCredentialsById($userId);

            if ($credentials === null) {
                throw new RuntimeException(sprintf('User [%s] was not found.', (string) $userId));
            }

            $normalized = array_values(array_unique(array_map(
                static fn(string $slug): string => strtolower(trim($slug)),
                $roleSlugs,
            )));

            $missing = $this->rbac->findMissingRoles($normalized);

            if ($missing !== []) {
                throw RoleNotFoundException::forSlugs($missing);
            }

            $currentPermissions = $this->rbac->getPermissionsForUser($credentials->id);
            $currentlyHasManage = in_array('roles.manage', $currentPermissions, true);
            $willKeepManage = $this->rolesGrantPermission($normalized, 'roles.manage');

            if ($currentlyHasManage && ! $willKeepManage) {
                if ($actorUserId !== null && (string) $actorUserId === (string) $credentials->id) {
                    throw AdminLockoutException::selfLockout('remove administrative privileges from');
                }

                if ($this->rbac->countActiveUsersWithPermission('roles.manage', excludingUserId: $credentials->id) === 0) {
                    throw AdminLockoutException::lastAdministrator();
                }
            }

            $this->rbac->syncUserRoles($credentials->id, $normalized);
            $this->sessionInvalidator?->invalidateUser($credentials->id, $credentials->email);

            return [
                'user_id' => $credentials->id,
                'roles' => $this->rbac->getRolesForUser($credentials->id),
                'permissions' => $this->rbac->getPermissionsForUser($credentials->id),
            ];
        });
    }

    /**
     * Updates a role's permission mappings and immediately invalidates sessions for all
     * users assigned to that role so removed permissions cannot linger in active JWTs.
     *
     * @param  list<string>  $permissionSlugs
     */
    public function syncRolePermissions(string $roleSlug, array $permissionSlugs): RoleDefinition
    {
        return $this->inTransaction(function () use ($roleSlug, $permissionSlugs): RoleDefinition {
            $this->rbac->lockPrivilegeMutation();

            $normalizedRole = strtolower(trim($roleSlug));

            if ($this->rbac->findMissingRoles([$normalizedRole]) !== []) {
                throw RoleNotFoundException::forSlugs([$normalizedRole]);
            }

            $normalizedPerms = array_values(array_unique(array_map(
                static fn(string $slug): string => strtolower(trim($slug)),
                $permissionSlugs,
            )));

            $missingPerms = $this->rbac->findMissingPermissions($normalizedPerms);

            if ($missingPerms !== []) {
                throw new RuntimeException(sprintf(
                    'Unknown permission(s): %s.',
                    implode(', ', $missingPerms),
                ));
            }

            $affectedUserIds = $this->rbac->getUserIdsForRole($normalizedRole);

            $this->rbac->syncRolePermissions($normalizedRole, $normalizedPerms);

            if (! in_array('roles.manage', $normalizedPerms, true)
                && $this->rbac->countActiveUsersWithPermission('roles.manage') === 0) {
                throw AdminLockoutException::lastAdministrator();
            }

            if ($affectedUserIds !== []) {
                $this->sessionInvalidator?->invalidateUsers($affectedUserIds);
            }

            foreach ($this->rbac->listRoles() as $role) {
                if ($role->slug === $normalizedRole) {
                    return $role;
                }
            }

            throw RoleNotFoundException::forSlugs([$normalizedRole]);
        });
    }

    /**
     * @param  list<string>  $roleSlugs
     */
    private function rolesGrantPermission(array $roleSlugs, string $permission): bool
    {
        if ($roleSlugs === []) {
            return false;
        }

        foreach ($this->rbac->listRoles() as $role) {
            if ($role->isActive && in_array($role->slug, $roleSlugs, true) && in_array($permission, $role->permissions, true)) {
                return true;
            }
        }

        return false;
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
