<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Modules\Auth\Rbac\RoleDefinition;

interface RbacRepositoryInterface
{
    /**
     * @return list<string>
     */
    public function getRolesForUser(int|string $userId): array;

    /**
     * @return list<string>
     */
    public function getPermissionsForUser(int|string $userId): array;

    /**
     * @return list<RoleDefinition>
     */
    public function listRoles(): array;

    /**
     * Returns any requested role slugs that do not exist (or are inactive).
     *
     * @param  list<string>  $slugs
     * @return list<string>
     */
    public function findMissingRoles(array $slugs): array;

    /**
     * Returns any requested permission slugs that do not exist.
     *
     * @param  list<string>  $slugs
     * @return list<string>
     */
    public function findMissingPermissions(array $slugs): array;

    /**
     * Replaces all roles assigned to the user with the given role slugs.
     *
     * @param  list<string>  $roleSlugs
     */
    public function syncUserRoles(int|string $userId, array $roleSlugs): void;

    /**
     * Replaces all permissions attached to a role slug.
     *
     * @param  list<string>  $permissionSlugs
     */
    public function syncRolePermissions(string $roleSlug, array $permissionSlugs): void;

    /**
     * Returns all user IDs currently assigned to the given role slug.
     *
     * @return list<int|string>
     */
    public function getUserIdsForRole(string $roleSlug): array;

    /**
     * Acquires a transaction-scoped privilege mutation lock to prevent concurrent
     * mutual demotion/deactivation from leaving zero active administrators.
     */
    public function lockPrivilegeMutation(): void;

    /**
     * Counts active users currently holding the given permission (optionally excluding one user).
     */
    public function countActiveUsersWithPermission(string $permissionSlug, int|string|null $excludingUserId = null): int;

    /**
     * Idempotently assigns a single role slug to a user (no-op if role does not exist).
     */
    public function assignRoleToUser(int|string $userId, string $roleSlug): void;

    /**
     * Idempotently seeds starter roles (`admin`, `user`) and permissions.
     */
    public function seedDefaults(): void;
}
