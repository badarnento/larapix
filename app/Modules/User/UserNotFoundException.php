<?php

declare(strict_types=1);

namespace App\Modules\User;

use RuntimeException;

final class UserNotFoundException extends RuntimeException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('User with ID %d was not found.', $id));
    }
}
