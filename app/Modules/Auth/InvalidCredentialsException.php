<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use RuntimeException;

final class InvalidCredentialsException extends RuntimeException
{
    public static function invalid(): self
    {
        return new self('Invalid email or password.');
    }

    public static function inactive(): self
    {
        return new self('Account is inactive.');
    }
}
