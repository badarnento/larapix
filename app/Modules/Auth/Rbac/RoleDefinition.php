<?php

declare(strict_types=1);

namespace App\Modules\Auth\Rbac;

final readonly class RoleDefinition
{
    /**
     * @param  list<string>  $permissions
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $slug,
        public ?string $description,
        public bool $isActive,
        public array $permissions = [],
    ) {}

    /**
     * @return array{
     *     id: int,
     *     name: string,
     *     slug: string,
     *     description: ?string,
     *     is_active: bool,
     *     permissions: list<string>
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'is_active' => $this->isActive,
            'permissions' => $this->permissions,
        ];
    }
}
