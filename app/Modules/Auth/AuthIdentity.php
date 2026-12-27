<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use Larapix\Core\Contracts\AuthenticatableInterface;

final readonly class AuthIdentity implements AuthenticatableInterface
{
    /**
     * @param  list<string>  $roles
     * @param  list<string>  $permissions
     * @param  array<string, mixed>  $claims
     */
    public function __construct(
        public int|string $id,
        public string $email,
        public string $name,
        public array $roles = [],
        public array $permissions = [],
        public array $claims = [],
    ) {}

    public function getAuthIdentifier(): int|string
    {
        return $this->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAuthClaims(): array
    {
        return [
            ...$this->claims,
            'email' => $this->email,
            'name' => $this->name,
            'roles' => $this->roles,
            'permissions' => $this->permissions,
        ];
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    /**
     * @param  list<string>  $roles
     */
    public function hasAnyRole(array $roles): bool
    {
        foreach ($roles as $role) {
            if ($this->hasRole($role)) {
                return true;
            }
        }

        return false;
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    /**
     * @param  list<string>  $permissions
     */
    public function hasAnyPermission(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }
}
