<?php

declare(strict_types=1);

namespace Larapix\Core\Services;

use Illuminate\Hashing\BcryptHasher;
use Larapix\Core\Contracts\PasswordHasherInterface;

final class BcryptPasswordHasher implements PasswordHasherInterface
{
    private readonly BcryptHasher $hasher;

    public function __construct(int $rounds = 12)
    {
        $this->hasher = new BcryptHasher(['rounds' => $rounds]);
    }

    public function hash(string $plain): string
    {
        return $this->hasher->make($plain);
    }

    public function verify(string $plain, string $hashed): bool
    {
        return $this->hasher->check($plain, $hashed);
    }

    public function needsRehash(string $hashed): bool
    {
        return $this->hasher->needsRehash($hashed);
    }
}
