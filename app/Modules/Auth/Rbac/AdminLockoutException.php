<?php

declare(strict_types=1);

namespace App\Modules\Auth\Rbac;

use RuntimeException;

final class AdminLockoutException extends RuntimeException
{
    public static function selfLockout(string $action): self
    {
        return new self(sprintf('Authenticated administrator cannot %s their own account.', $action));
    }

    public static function lastAdministrator(): self
    {
        return new self('Operation rejected: at least one active administrator with roles.manage permission must remain.');
    }
}
