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
     * Replaces all roles assigned to the user with the given role slugs.
     *
     * @param  list<string>  $roleSlugs
     */
    public function syncUserRoles(int|string $userId, array $roleSlugs): void;

    /**
     * Idempotently assigns a single role slug to a user (no-op if role does not exist).
     */
    public function assignRoleToUser(int|string $userId, string $roleSlug): void;

    /**
     * Idempotently seeds starter roles (`admin`, `user`) and permissions.
     */
    public function seedDefaults(): void;
}
