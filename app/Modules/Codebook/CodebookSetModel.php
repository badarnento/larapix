<?php

declare(strict_types=1);

namespace App\Modules\Codebook;

use Illuminate\Database\Eloquent\Model;
use Larapix\Core\Database\SchemaResolver;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property bool $is_active
 * @property array<string, mixed>|null $metadata
 */
final class CodebookSetModel extends Model
{
    protected $table = 'codebook_sets';

    /** @var list<string> */
    protected $fillable = [
        'code',
        'name',
        'description',
        'is_active',
        'metadata',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'is_active' => 'bool',
        'metadata' => 'array',
    ];

    public function getTable(): string
    {
        return SchemaResolver::qualifyFromConfig($this->getConnection(), SchemaResolver::SYSTEM, 'codebook_sets');
    }
}
