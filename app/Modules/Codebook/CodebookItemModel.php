<?php

declare(strict_types=1);

namespace App\Modules\Codebook;

use Illuminate\Database\Eloquent\Model;
use Larapix\Core\Database\SchemaResolver;

/**
 * @property int $id
 * @property int $set_id
 * @property string $code
 * @property string $label
 * @property string|null $description
 * @property int $sort_order
 * @property bool $is_active
 * @property array<string, mixed>|null $metadata
 */
final class CodebookItemModel extends Model
{
    protected $table = 'codebook_items';

    /** @var list<string> */
    protected $fillable = [
        'set_id',
        'code',
        'label',
        'description',
        'sort_order',
        'is_active',
        'metadata',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'set_id' => 'int',
        'sort_order' => 'int',
        'is_active' => 'bool',
        'metadata' => 'array',
    ];

    public function getTable(): string
    {
        return SchemaResolver::qualifyFromConfig($this->getConnection(), SchemaResolver::SYSTEM, 'codebook_items');
    }
}
