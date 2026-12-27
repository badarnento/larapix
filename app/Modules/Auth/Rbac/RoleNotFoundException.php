<?php

declare(strict_types=1);

namespace App\Modules\Auth\Rbac;

use RuntimeException;

final class RoleNotFoundException extends RuntimeException
{
    /**
     * @param  list<string>  $slugs
     */
    public static function forSlugs(array $slugs): self
    {
        return new self('Unknown or inactive role(s): ' . implode(', ', $slugs));
    }
}
