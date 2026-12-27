<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Auth\RbacRepositoryInterface;
use Larapix\Core\Database\SeederInterface;

/**
 * Idempotently seeds starter RBAC roles (`admin`, `user`) and permissions.
 *
 * Admin accounts are provisioned explicitly by operators via
 * `php artisan auth:create-admin` — never hardcoded in seeders.
 */
final class DatabaseSeeder implements SeederInterface
{
    public function __construct(
        private readonly RbacRepositoryInterface $rbac,
    ) {}

    public function run(): void
    {
        $this->rbac->seedDefaults();
    }
}
