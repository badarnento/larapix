<?php

declare(strict_types=1);

namespace App\Modules\Auth\Rbac;

use RuntimeException;

final class RbacUserNotFoundException extends RuntimeException
{
    public static function forId(int|string $userId): self
    {
        return new self(sprintf('User [%s] was not found.', (string) $userId));
    }
}
