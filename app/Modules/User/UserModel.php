<?php

declare(strict_types=1);

namespace App\Modules\User;

use Illuminate\Database\Eloquent\Model;
use Larapix\Core\Database\SchemaResolver;
use Larapix\Core\Database\UsesSchema;

/**
 * Eloquent model confined to User module Persistence (`credentials.users` on pgsql/sqlsrv).
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property bool $is_active
 * @property \Carbon\CarbonInterface|null $created_at
 * @property \Carbon\CarbonInterface|null $updated_at
 */
final class UserModel extends Model
{
    use UsesSchema;

    protected $table = 'users';

    protected $fillable = [
        'name',
        'email',
        'password',
        'is_active',
    ];

    protected $hidden = [
        'password',
    ];

    protected function databaseSchema(): string
    {
        return SchemaResolver::CREDENTIALS;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'bool',
        ];
    }
}
