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
                permissions: ['roles.manage', 'users.delete', 'users.read', 'users.write'],
            ),
            'user' => new RoleDefinition(
                id: 2,
                name: 'Standard User',
                slug: 'user',
                description: 'Least-privilege standard API user',
                isActive: true,
                permissions: ['users.read'],
            ),
        ];
    }
}
