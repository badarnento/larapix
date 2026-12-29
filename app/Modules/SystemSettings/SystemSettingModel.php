<?php

declare(strict_types=1);

namespace App\Modules\SystemSettings;

use Illuminate\Database\Eloquent\Model;
use Larapix\Core\Database\SchemaResolver;

/**
 * @property int $id
 * @property string $group
 * @property string $key
 * @property string|null $value
 * @property string|null $encrypted_value
 * @property string $value_type
 * @property string|null $description
 * @property bool $is_public
 * @property bool $is_encrypted
 * @property int $revision
 * @property string|null $updated_by
 */
final class SystemSettingModel extends Model
{
    protected $table = 'system_settings';

    /** @var list<string> */
    protected $fillable = [
        'group',
        'key',
        'value',
        'encrypted_value',
        'value_type',
        'description',
        'is_public',
        'is_encrypted',
        'revision',
        'updated_by',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'is_public' => 'bool',
        'is_encrypted' => 'bool',
        'revision' => 'int',
    ];

    public function getTable(): string
    {
        return SchemaResolver::qualifyFromConfig($this->getConnection(), SchemaResolver::SYSTEM, 'system_settings');
    }
}
