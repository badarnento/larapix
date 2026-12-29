<?php

declare(strict_types=1);

namespace App\Modules\Auth\Rbac;

use App\Modules\Auth\RbacRepositoryInterface;
use Illuminate\Database\Connection;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Database\SchemaResolver;
use RuntimeException;

/**
 * Driver-aware RBAC persistence (`credentials.{roles,permissions,role_permissions,user_roles}` on pgsql).
 */
final class DatabaseRbacRepository implements RbacRepositoryInterface
{
    /** @var array<string, array{name: string, description: string}> */
    private const DEFAULT_PERMISSIONS = [
        'users.read' => ['name' => 'Read Users', 'description' => 'List and view user records'],
        'users.write' => ['name' => 'Write Users', 'description' => 'Update user profiles and status'],
        'users.delete' => ['name' => 'Delete Users', 'description' => 'Delete user records'],
        'roles.manage' => ['name' => 'Manage Roles', 'description' => 'View roles and assign user roles'],
        'audit_trails.read' => ['name' => 'Read Audit Trails', 'description' => 'View append-only audit trail history'],
        'codebook.read' => ['name' => 'Read Codebook', 'description' => 'Lookup and list shared reference codebook sets and items'],
        'codebook.manage' => ['name' => 'Manage Codebook', 'description' => 'Create, update, and delete codebook sets and items'],
        'settings.read' => ['name' => 'Read System Settings', 'description' => 'List and view system settings (encrypted values masked)'],
        'settings.manage' => ['name' => 'Manage System Settings', 'description' => 'Create, update, and delete dynamic system settings'],
    ];

    /** @var array<string, array{name: string, description: string, permissions: list<string>}> */
    private const DEFAULT_ROLES = [
        'admin' => [
            'name' => 'Administrator',
            'description' => 'Full starter API administrative access',
            'permissions' => [
                'users.read',
                'users.write',
                'users.delete',
                'roles.manage',
                'audit_trails.read',
                'codebook.read',
                'codebook.manage',
                'settings.read',
                'settings.manage',
            ],
        ],
        'user' => [
            'name' => 'Standard User',
            'description' => 'Least-privilege standard API user (self-service via /api/v1/auth/me)',
            'permissions' => [],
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
     * @param  list<string>  $slugs
     * @return list<string>
     */
    public function findMissingPermissions(array $slugs): array
    {
        $this->database->boot();
        $normalized = array_values(array_unique($slugs));

        if ($normalized === []) {
            return [];
        }

        $found = $this->database->connection()
            ->table($this->table('permissions'))
            ->whereIn('slug', $normalized)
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
        $usersTable = $this->table('users');
        $rolesTable = $this->table('roles');
        $userRolesTable = $this->table('user_roles');
        $normalized = array_values(array_unique($roleSlugs));

        $this->database->transaction(
            static function (Connection $connection) use ($usersTable, $rolesTable, $userRolesTable, $userId, $normalized): void {
                // Serialize concurrent role updates for the same user on drivers supporting row locks
                if ($connection->getDriverName() !== 'sqlite') {
                    $connection->table($usersTable)->where('id', $userId)->lockForUpdate()->first();
                }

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

    /**
     * @param  list<string>  $permissionSlugs
     */
    public function syncRolePermissions(string $roleSlug, array $permissionSlugs): void
    {
        $this->database->boot();
        $rolesTable = $this->table('roles');
        $permissionsTable = $this->table('permissions');
        $rolePermissionsTable = $this->table('role_permissions');
        $normalized = array_values(array_unique($permissionSlugs));

        $this->database->transaction(
            static function (Connection $connection) use ($rolesTable, $permissionsTable, $rolePermissionsTable, $roleSlug, $normalized): void {
                $roleQuery = $connection->table($rolesTable)->where('slug', $roleSlug)->where('is_active', true);

                if ($connection->getDriverName() !== 'sqlite') {
                    $roleQuery->lockForUpdate();
                }

                $roleId = $roleQuery->value('id');

                if ($roleId === null) {
                    return;
                }

                $now = gmdate('Y-m-d H:i:s');

                $permissionIds = $normalized !== []
                    ? $connection->table($permissionsTable)
                        ->whereIn('slug', $normalized)
                        ->pluck('id')
                        ->all()
                    : [];

                $connection->table($rolePermissionsTable)
                    ->where('role_id', (int) $roleId)
                    ->delete();

                foreach ($permissionIds as $permissionId) {
                    $connection->table($rolePermissionsTable)->insert([
                        'role_id' => (int) $roleId,
                        'permission_id' => (int) $permissionId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            },
        );
    }

    public function getUserIdsForRole(string $roleSlug): array
    {
        $this->database->boot();
        $rolesTable = $this->table('roles');
        $userRolesTable = $this->table('user_roles');

        $rows = $this->database->connection()
            ->table($userRolesTable)
            ->join($rolesTable, $rolesTable . '.id', '=', $userRolesTable . '.role_id')
            ->where($rolesTable . '.slug', $roleSlug)
            ->pluck($userRolesTable . '.user_id')
            ->all();

        $userIds = [];

        foreach ($rows as $id) {
            if (is_int($id) || is_string($id)) {
                $userIds[] = is_string($id) && ctype_digit($id) ? (int) $id : $id;
            }
        }

        return array_values(array_unique($userIds, SORT_REGULAR));
    }

    public function lockPrivilegeMutation(): void
    {
        $this->database->boot();
        $connection = $this->database->connection();
        $driver = strtolower($connection->getDriverName());

        if ($driver === 'pgsql') {
            $connection->selectOne('SELECT pg_advisory_xact_lock(716420194)');

            return;
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $connection->table($this->table('permissions'))
                ->where('slug', 'roles.manage')
                ->lockForUpdate()
                ->first();

            return;
        }

        if ($driver === 'sqlite') {
            // Immediately promote the deferred SQLite transaction to a write lock before any reads
            // (single-node local storage only; use PostgreSQL or MySQL for multi-node deployments).
            $connection->table($this->table('permissions'))
                ->where('slug', 'roles.manage')
                ->update(['slug' => 'roles.manage']);

            return;
        }

        throw new RuntimeException(sprintf(
            'Unsupported database driver "%s" for serialized privilege-mutation locking.',
            $driver,
        ));
    }

    public function countActiveUsersWithPermission(string $permissionSlug, int|string|null $excludingUserId = null): int
    {
        $this->database->boot();
        $usersTable = $this->table('users');
        $userRolesTable = $this->table('user_roles');
        $rolesTable = $this->table('roles');
        $rolePermissionsTable = $this->table('role_permissions');
        $permissionsTable = $this->table('permissions');

        $query = $this->database->connection()
            ->table($usersTable)
            ->join($userRolesTable, $userRolesTable . '.user_id', '=', $usersTable . '.id')
            ->join($rolesTable, $rolesTable . '.id', '=', $userRolesTable . '.role_id')
            ->join($rolePermissionsTable, $rolePermissionsTable . '.role_id', '=', $rolesTable . '.id')
            ->join($permissionsTable, $permissionsTable . '.id', '=', $rolePermissionsTable . '.permission_id')
            ->where($usersTable . '.is_active', true)
            ->where($rolesTable . '.is_active', true)
            ->where($permissionsTable . '.slug', $permissionSlug);

        if ($excludingUserId !== null) {
            $query->where($usersTable . '.id', '!=', $excludingUserId);
        }

        return (int) $query->distinct()->count($usersTable . '.id');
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

        $now = gmdate('Y-m-d H:i:s');
        $connection->table($userRolesTable)->insertOrIgnore([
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
