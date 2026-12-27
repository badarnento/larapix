<?php

declare(strict_types=1);

namespace Larapix\Core\Contracts;

interface AuthenticatableInterface
{
    public function getAuthIdentifier(): int|string;

    /**
     * @return array<string, mixed>
     */
    public function getAuthClaims(): array;
}
