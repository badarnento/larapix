<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Modules\Auth\Rbac\RoleDefinition;
use App\Modules\Auth\RbacRepositoryInterface;

final class InMemoryRbacRepository implements RbacRepositoryInterface
{
    /**
     * @var array<string, RoleDefinition>
     */
    private array $roles = [];

    /**
     * @var array<string, list<string>>
     */
    private array $userRoles = [];

    public function __construct()
    {
        $this->seedDefaults();
    }

    public function getRolesForUser(int|string $userId): array
    {
        $assigned = $this->userRoles[(string) $userId] ?? [];
        $active = [];

        foreach ($assigned as $slug) {
            if (isset($this->roles[$slug]) && $this->roles[$slug]->isActive) {
                $active[] = $slug;
            }
        }

        sort($active);

        return array_values(array_unique($active));
    }

    public function getPermissionsForUser(int|string $userId): array
    {
        $permissions = [];

        foreach ($this->getRolesForUser($userId) as $slug) {
            foreach ($this->roles[$slug]->permissions as $permission) {
                $permissions[] = $permission;
            }
        }

        sort($permissions);

        return array_values(array_unique($permissions));
    }

    public function listRoles(): array
    {
        return array_values($this->roles);
    }

    public function findMissingRoles(array $slugs): array
    {
        $missing = [];

        foreach (array_unique($slugs) as $slug) {
            if (! isset($this->roles[$slug]) || ! $this->roles[$slug]->isActive) {
                $missing[] = $slug;
            }
        }

        return array_values($missing);
    }

    /**
     * @var list<string>
     */
    private array $knownPermissions = ['audit_trails.read', 'roles.manage', 'users.delete', 'users.read', 'users.write'];

    public function findMissingPermissions(array $slugs): array
    {
        $missing = [];

        foreach (array_unique($slugs) as $slug) {
            if (! in_array($slug, $this->knownPermissions, true)) {
                $missing[] = $slug;
            }
        }

        return array_values($missing);
    }

    public function syncUserRoles(int|string $userId, array $roleSlugs): void
    {
        $valid = [];

        foreach (array_unique($roleSlugs) as $slug) {
            if (isset($this->roles[$slug]) && $this->roles[$slug]->isActive) {
                $valid[] = $slug;
            }
        }

        $this->userRoles[(string) $userId] = array_values($valid);
    }

    public function syncRolePermissions(string $roleSlug, array $permissionSlugs): void
    {
        if (! isset($this->roles[$roleSlug]) || ! $this->roles[$roleSlug]->isActive) {
            return;
        }

        $existing = $this->roles[$roleSlug];
        $valid = array_values(array_unique(array_filter(
            $permissionSlugs,
            fn(string $slug): bool => in_array($slug, $this->knownPermissions, true),
        )));
        sort($valid);

        $this->roles[$roleSlug] = new RoleDefinition(
            id: $existing->id,
            name: $existing->name,
            slug: $existing->slug,
            description: $existing->description,
            isActive: $existing->isActive,
            permissions: $valid,
        );
    }

    public function getUserIdsForRole(string $roleSlug): array
    {
        $ids = [];

        foreach ($this->userRoles as $userId => $roles) {
            if (in_array($roleSlug, $roles, true)) {
                $ids[] = is_int($userId) ? $userId : (ctype_digit($userId) ? (int) $userId : $userId);
            }
        }

        return $ids;
    }

    public function lockPrivilegeMutation(): void
    {
        // Single-process in-memory test double
    }

    public function countActiveUsersWithPermission(string $permissionSlug, int|string|null $excludingUserId = null): int
    {
        $count = 0;

        foreach (array_keys($this->userRoles) as $userId) {
            if ($excludingUserId !== null && $userId === (string) $excludingUserId) {
                continue;
            }

            if (in_array($permissionSlug, $this->getPermissionsForUser($userId), true)) {
                $count++;
            }
        }

        return $count;
    }

    public function assignRoleToUser(int|string $userId, string $roleSlug): void
    {
        if (! isset($this->roles[$roleSlug]) || ! $this->roles[$roleSlug]->isActive) {
            return;
        }

        $key = (string) $userId;
        $existing = $this->userRoles[$key] ?? [];

        if (! in_array($roleSlug, $existing, true)) {
            $existing[] = $roleSlug;
            $this->userRoles[$key] = $existing;
        }
    }

    public function seedDefaults(): void
    {
        $this->roles = [
            'admin' => new RoleDefinition(
                id: 1,
                name: 'Administrator',
                slug: 'admin',
                description: 'Full starter API administrative access',
                isActive: true,
                permissions: [
                    'audit_trails.read',
                    'codebook.manage',
                    'codebook.read',
                    'roles.manage',
                    'settings.manage',
                    'settings.read',
                    'users.delete',
                    'users.read',
                    'users.write',
                ],
            ),
            'user' => new RoleDefinition(
                id: 2,
                name: 'Standard User',
                slug: 'user',
                description: 'Least-privilege standard API user (self-service via /api/v1/auth/me)',
                isActive: true,
                permissions: [],
            ),
        ];
    }
}
