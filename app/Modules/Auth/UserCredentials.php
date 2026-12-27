<?php

declare(strict_types=1);

namespace App\Modules\Auth;

final readonly class UserCredentials
{
    public function __construct(
        public int|string $id,
        public string $name,
        public string $email,
        public string $passwordHash,
        public bool $isActive,
    ) {}
}
