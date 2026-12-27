<?php

declare(strict_types=1);

namespace Larapi\Core\Contracts;

interface PasswordHasherInterface
{
    public function hash(string $plain): string;

    public function verify(string $plain, string $hashed): bool;

    public function needsRehash(string $hashed): bool;
}
