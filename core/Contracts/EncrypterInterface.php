<?php

declare(strict_types=1);

namespace Larapi\Core\Contracts;

interface EncrypterInterface
{
    public function encrypt(string $plainText): string;

    public function decrypt(string $cipherText): string;
}
