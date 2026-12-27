<?php

declare(strict_types=1);

namespace App\Modules\Auth\Rbac;

use App\Modules\Auth\AuthIdentity;
use App\Modules\Auth\RbacRepositoryInterface;
use App\Modules\Auth\UserCredentialsProviderInterface;
use RuntimeException;

/**
 * Role and permission evaluation & management service.
 *
 * Uses short-lived JWT claims by default (zero extra DB queries per request)
 * and optionally performs fresh DB lookups when `auth.rbac.fresh_lookup` is enabled.
 */
final class RbacService
{
    public function __construct(
        private readonly RbacRepositoryInterface $rbac,
        private readonly UserCredentialsProviderInterface $credentialsProvider,
        private readonly bool $freshLookup = false,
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
    public function syncUserRoles(int|string $userId, array $roleSlugs): array
    {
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

        $this->rbac->syncUserRoles($credentials->id, $normalized);

        return [
            'user_id' => $credentials->id,
            'roles' => $this->rbac->getRolesForUser($credentials->id),
            'permissions' => $this->rbac->getPermissionsForUser($credentials->id),
        ];
    }
}
