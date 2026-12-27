<?php

declare(strict_types=1);

namespace App\Modules\User;

final readonly class UserEntity
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
        public bool $isActive,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {}
}
