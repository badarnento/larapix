<?php

declare(strict_types=1);

namespace App\Modules\Auth\Rbac;

use App\Modules\Auth\RbacRepositoryInterface;
use Illuminate\Database\Connection;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Database\SchemaResolver;

/**
 * Driver-aware RBAC persistence (`credentials.{roles,permissions,role_permissions,user_roles}` on pgsql/sqlsrv).
 */
final class DatabaseRbacRepository implements RbacRepositoryInterface
{
    /** @var array<string, array{name: string, description: string}> */
    private const DEFAULT_PERMISSIONS = [
        'users.read' => ['name' => 'Read Users', 'description' => 'List and view user records'],
        'users.write' => ['name' => 'Write Users', 'description' => 'Update user profiles and status'],
        'users.delete' => ['name' => 'Delete Users', 'description' => 'Delete user records'],
        'roles.manage' => ['name' => 'Manage Roles', 'description' => 'View roles and assign user roles'],
    ];

    /** @var array<string, array{name: string, description: string, permissions: list<string>}> */
    private const DEFAULT_ROLES = [
        'admin' => [
            'name' => 'Administrator',
            'description' => 'Full starter API administrative access',
            'permissions' => ['users.read', 'users.write', 'users.delete', 'roles.manage'],
        ],
        'user' => [
            'name' => 'Standard User',
            'description' => 'Least-privilege standard API user',
            'permissions' => ['users.read'],
        ],
    ];

    public function __construct(
        private readonly DatabaseManager $database,
    ) {}

    /**
     * @return list<string>
     */
    public function getRolesForUser(int|string $userId): array
    {
        $this->database->boot();
        $rolesTable = $this->table('roles');
        $userRolesTable = $this->table('user_roles');

        $rows = $this->database->connection()
            ->table($rolesTable)
            ->join($userRolesTable, $rolesTable . '.id', '=', $userRolesTable . '.role_id')
            ->where($userRolesTable . '.user_id', $userId)
            ->where($rolesTable . '.is_active', true)
            ->orderBy($rolesTable . '.slug')
            ->pluck($rolesTable . '.slug')
            ->all();

        $slugs = [];

        foreach ($rows as $slug) {
            if (is_string($slug) && $slug !== '') {
                $slugs[] = $slug;
            }
        }

        return array_values(array_unique($slugs));
    }

    /**
     * @return list<string>
     */
    public function getPermissionsForUser(int|string $userId): array
    {
        $this->database->boot();
        $permissionsTable = $this->table('permissions');
        $rolePermissionsTable = $this->table('role_permissions');
        $rolesTable = $this->table('roles');
        $userRolesTable = $this->table('user_roles');

        $rows = $this->database->connection()
            ->table($permissionsTable)
            ->join($rolePermissionsTable, $permissionsTable . '.id', '=', $rolePermissionsTable . '.permission_id')
            ->join($rolesTable, $rolesTable . '.id', '=', $rolePermissionsTable . '.role_id')
            ->join($userRolesTable, $rolesTable . '.id', '=', $userRolesTable . '.role_id')
            ->where($userRolesTable . '.user_id', $userId)
            ->where($rolesTable . '.is_active', true)
            ->orderBy($permissionsTable . '.slug')
            ->pluck($permissionsTable . '.slug')
            ->all();

        $slugs = [];

        foreach ($rows as $slug) {
            if (is_string($slug) && $slug !== '') {
                $slugs[] = $slug;
            }
        }

        return array_values(array_unique($slugs));
    }

    /**
     * @return list<RoleDefinition>
     */
    public function listRoles(): array
    {
        $this->database->boot();
        $connection = $this->database->connection();
        $rolesTable = $this->table('roles');
        $permissionsTable = $this->table('permissions');
        $rolePermissionsTable = $this->table('role_permissions');

        $roleRows = $connection->table($rolesTable)->orderBy('id')->get();
        $permRows = $connection->table($rolePermissionsTable)
            ->join($permissionsTable, $permissionsTable . '.id', '=', $rolePermissionsTable . '.permission_id')
            ->select([$rolePermissionsTable . '.role_id', $permissionsTable . '.slug'])
            ->orderBy($permissionsTable . '.slug')
            ->get();

        /** @var array<int, list<string>> $permsByRole */
        $permsByRole = [];

        foreach ($permRows as $permRow) {
            $roleId = (int) ($permRow->role_id ?? 0);
            $slug = (string) ($permRow->slug ?? '');

            if ($roleId > 0 && $slug !== '') {
                $permsByRole[$roleId][] = $slug;
            }
        }

        $definitions = [];

        foreach ($roleRows as $row) {
            $id = (int) ($row->id ?? 0);
            $definitions[] = new RoleDefinition(
                id: $id,
                name: (string) ($row->name ?? ''),
                slug: (string) ($row->slug ?? ''),
                description: is_string($row->description ?? null) ? $row->description : null,
                isActive: (bool) ($row->is_active ?? true),
                permissions: array_values(array_unique($permsByRole[$id] ?? [])),
            );
        }

        return $definitions;
    }

    /**
     * @param  list<string>  $slugs
     * @return list<string>
     */
    public function findMissingRoles(array $slugs): array
    {
        $this->database->boot();
        $normalized = array_values(array_unique($slugs));

        if ($normalized === []) {
            return [];
        }

        $found = $this->database->connection()
            ->table($this->table('roles'))
            ->whereIn('slug', $normalized)
            ->where('is_active', true)
            ->pluck('slug')
            ->all();

        $foundStrings = array_values(array_filter($found, 'is_string'));

        return array_values(array_diff($normalized, $foundStrings));
    }

    /**
     * @param  list<string>  $roleSlugs
     */
    public function syncUserRoles(int|string $userId, array $roleSlugs): void
    {
        $this->database->boot();
        $rolesTable = $this->table('roles');
        $userRolesTable = $this->table('user_roles');
        $normalized = array_values(array_unique($roleSlugs));

        $this->database->transaction(
            static function (Connection $connection) use ($rolesTable, $userRolesTable, $userId, $normalized): void {
                $now = gmdate('Y-m-d H:i:s');

                $roleIds = $normalized !== []
                    ? $connection->table($rolesTable)
                        ->whereIn('slug', $normalized)
                        ->where('is_active', true)
                        ->pluck('id')
                        ->all()
                    : [];

                $connection->table($userRolesTable)
                    ->where('user_id', $userId)
                    ->delete();

                foreach ($roleIds as $roleId) {
                    $connection->table($userRolesTable)->insert([
                        'user_id' => $userId,
                        'role_id' => (int) $roleId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            },
        );
    }

    public function assignRoleToUser(int|string $userId, string $roleSlug): void
    {
        $this->database->boot();
        $connection = $this->database->connection();
        $rolesTable = $this->table('roles');
        $userRolesTable = $this->table('user_roles');

        $roleId = $connection->table($rolesTable)
            ->where('slug', $roleSlug)
            ->where('is_active', true)
            ->value('id');

        if ($roleId === null) {
            return;
        }

        $exists = $connection->table($userRolesTable)
            ->where('user_id', $userId)
            ->where('role_id', (int) $roleId)
            ->exists();

        if ($exists) {
            return;
        }

        $now = gmdate('Y-m-d H:i:s');
        $connection->table($userRolesTable)->insert([
            'user_id' => $userId,
            'role_id' => (int) $roleId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function seedDefaults(): void
    {
        $this->database->boot();
        $rolesTable = $this->table('roles');
        $permissionsTable = $this->table('permissions');
        $rolePermissionsTable = $this->table('role_permissions');

        $this->database->transaction(
            static function (Connection $connection) use ($rolesTable, $permissionsTable, $rolePermissionsTable): void {
                $now = gmdate('Y-m-d H:i:s');

                /** @var array<string, int> $permissionIds */
                $permissionIds = [];

                foreach (self::DEFAULT_PERMISSIONS as $slug => $meta) {
                    $existingId = $connection->table($permissionsTable)->where('slug', $slug)->value('id');

                    if ($existingId !== null) {
                        $permissionIds[$slug] = (int) $existingId;
                    } else {
                        $permissionIds[$slug] = (int) $connection->table($permissionsTable)->insertGetId([
                            'name' => $meta['name'],
                            'slug' => $slug,
                            'description' => $meta['description'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }

                foreach (self::DEFAULT_ROLES as $slug => $meta) {
                    $existingRoleId = $connection->table($rolesTable)->where('slug', $slug)->value('id');

                    if ($existingRoleId !== null) {
                        $roleId = (int) $existingRoleId;
                    } else {
                        $roleId = (int) $connection->table($rolesTable)->insertGetId([
                            'name' => $meta['name'],
                            'slug' => $slug,
                            'description' => $meta['description'],
                            'is_active' => true,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    foreach ($meta['permissions'] as $permSlug) {
                        $permId = $permissionIds[$permSlug] ?? null;

                        if ($permId === null) {
                            continue;
                        }

                        $linked = $connection->table($rolePermissionsTable)
                            ->where('role_id', $roleId)
                            ->where('permission_id', $permId)
                            ->exists();

                        if (! $linked) {
                            $connection->table($rolePermissionsTable)->insert([
                                'role_id' => $roleId,
                                'permission_id' => $permId,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        }
                    }
                }
            },
        );
    }

    private function table(string $table): string
    {
        return $this->database->table(SchemaResolver::CREDENTIALS, $table);
    }
}
