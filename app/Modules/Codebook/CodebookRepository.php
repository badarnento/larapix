<?php

declare(strict_types=1);

namespace App\Modules\Codebook;

use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Larapix\Core\Database\DatabaseManager;

/**
 * Eloquent-backed repository for `system.codebook_sets` and `system.codebook_items`.
 * All mutations use Eloquent models so AuditTrails captures lifecycle events automatically.
 */
final class CodebookRepository
{
    public function __construct(
        private readonly DatabaseManager $database,
    ) {}

    /**
     * @return array{items: list<CodebookSetRecord>, total: int}
     */
    public function paginateSets(int $limit = 20, int $offset = 0, ?bool $isActive = null, ?string $search = null): array
    {
        $this->database->boot();

        $query = CodebookSetModel::query();

        if ($isActive !== null) {
            $query->where('is_active', $isActive);
        }

        if ($search !== null && trim($search) !== '') {
            $needle = '%' . strtolower(trim($search)) . '%';
            $query->where(static function ($q) use ($needle): void {
                $q->whereRaw('LOWER(code) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(name) LIKE ?', [$needle]);
            });
        }

        $total = $query->count();

        /** @var list<CodebookSetModel> $models */
        $models = $query
            ->orderBy('code', 'asc')
            ->limit(max(1, $limit))
            ->offset(max(0, $offset))
            ->get()
            ->all();

        return [
            'items' => array_map($this->mapSet(...), $models),
            'total' => $total,
        ];
    }

    public function findSetByCode(string $code): ?CodebookSetRecord
    {
        $this->database->boot();

        $model = CodebookSetModel::query()->where('code', $code)->first();

        return $model instanceof CodebookSetModel ? $this->mapSet($model) : null;
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function createSet(
        string $code,
        string $name,
        ?string $description,
        bool $isActive,
        ?array $metadata,
    ): CodebookSetRecord {
        $this->database->boot();

        try {
            $model = new CodebookSetModel();
            $model->fill([
                'code' => $code,
                'name' => $name,
                'description' => $description,
                'is_active' => $isActive,
                'metadata' => $metadata,
            ]);
            $model->save();
        } catch (QueryException $exception) {
            if ($this->isUniqueConstraintViolation($exception)) {
                throw CodebookException::setAlreadyExists($code);
            }

            throw $exception;
        }

        return $this->mapSet($model);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function updateSet(
        string $code,
        ?string $name = null,
        ?string $description = null,
        bool $descriptionProvided = false,
        ?bool $isActive = null,
        ?array $metadata = null,
        bool $metadataProvided = false,
    ): CodebookSetRecord {
        $this->database->boot();

        $model = CodebookSetModel::query()->where('code', $code)->first();

        if (! $model instanceof CodebookSetModel) {
            throw CodebookException::setNotFound($code);
        }

        if ($name !== null) {
            $model->name = $name;
        }

        if ($descriptionProvided) {
            $model->description = $description;
        }

        if ($isActive !== null) {
            $model->is_active = $isActive;
        }

        if ($metadataProvided) {
            $model->metadata = $metadata;
        }

        $model->save();

        return $this->mapSet($model);
    }

    public function deleteSet(string $code): void
    {
        $this->database->boot();

        // Lock parent set row before enumerating child items so concurrent createItem()
        // cannot insert a child that gets silently cascade-deleted without an Eloquent event.
        $model = $this->findSetModelForUpdate($code);

        if (! $model instanceof CodebookSetModel) {
            throw CodebookException::setNotFound($code);
        }

        /** @var list<CodebookItemModel> $items */
        $items = CodebookItemModel::query()->where('set_id', $model->id)->get()->all();

        foreach ($items as $item) {
            $item->delete();
        }

        $model->delete();
    }

    /**
     * @return list<CodebookItemRecord>
     */
    public function listItemsBySetCode(string $setCode, bool $activeOnly = true): array
    {
        $this->database->boot();

        $set = CodebookSetModel::query()->where('code', $setCode)->first();

        if (! $set instanceof CodebookSetModel) {
            throw CodebookException::setNotFound($setCode);
        }

        if ($activeOnly && ! $set->is_active) {
            return [];
        }

        $query = CodebookItemModel::query()
            ->where('set_id', $set->id)
            ->orderBy('sort_order', 'asc')
            ->orderBy('code', 'asc');

        if ($activeOnly) {
            $query->where('is_active', true);
        }

        /** @var list<CodebookItemModel> $models */
        $models = $query->get()->all();

        return array_map(
            fn(CodebookItemModel $item): CodebookItemRecord => $this->mapItem($item, $set->code),
            $models,
        );
    }

    public function findItem(string $setCode, string $itemCode): ?CodebookItemRecord
    {
        $this->database->boot();

        $set = CodebookSetModel::query()->where('code', $setCode)->first();

        if (! $set instanceof CodebookSetModel) {
            return null;
        }

        $item = CodebookItemModel::query()
            ->where('set_id', $set->id)
            ->where('code', $itemCode)
            ->first();

        return $item instanceof CodebookItemModel ? $this->mapItem($item, $set->code) : null;
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function createItem(
        string $setCode,
        string $itemCode,
        string $label,
        ?string $description,
        int $sortOrder,
        bool $isActive,
        ?array $metadata,
    ): CodebookItemRecord {
        $this->database->boot();

        // Serialize against concurrent deleteSet() on the same parent set row.
        $set = $this->findSetModelForUpdate($setCode);

        if (! $set instanceof CodebookSetModel) {
            throw CodebookException::setNotFound($setCode);
        }

        try {
            $model = new CodebookItemModel();
            $model->fill([
                'set_id' => $set->id,
                'code' => $itemCode,
                'label' => $label,
                'description' => $description,
                'sort_order' => $sortOrder,
                'is_active' => $isActive,
                'metadata' => $metadata,
            ]);
            $model->save();
        } catch (QueryException $exception) {
            if ($this->isUniqueConstraintViolation($exception)) {
                throw CodebookException::itemAlreadyExists($setCode, $itemCode);
            }

            throw $exception;
        }

        return $this->mapItem($model, $set->code);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function updateItem(
        string $setCode,
        string $itemCode,
        ?string $label = null,
        ?string $description = null,
        bool $descriptionProvided = false,
        ?int $sortOrder = null,
        ?bool $isActive = null,
        ?array $metadata = null,
        bool $metadataProvided = false,
    ): CodebookItemRecord {
        $this->database->boot();

        $set = CodebookSetModel::query()->where('code', $setCode)->first();

        if (! $set instanceof CodebookSetModel) {
            throw CodebookException::setNotFound($setCode);
        }

        $model = CodebookItemModel::query()
            ->where('set_id', $set->id)
            ->where('code', $itemCode)
            ->first();

        if (! $model instanceof CodebookItemModel) {
            throw CodebookException::itemNotFound($setCode, $itemCode);
        }

        if ($label !== null) {
            $model->label = $label;
        }

        if ($descriptionProvided) {
            $model->description = $description;
        }

        if ($sortOrder !== null) {
            $model->sort_order = $sortOrder;
        }

        if ($isActive !== null) {
            $model->is_active = $isActive;
        }

        if ($metadataProvided) {
            $model->metadata = $metadata;
        }

        $model->save();

        return $this->mapItem($model, $set->code);
    }

    public function deleteItem(string $setCode, string $itemCode): void
    {
        $this->database->boot();

        $set = CodebookSetModel::query()->where('code', $setCode)->first();

        if (! $set instanceof CodebookSetModel) {
            throw CodebookException::setNotFound($setCode);
        }

        $model = CodebookItemModel::query()
            ->where('set_id', $set->id)
            ->where('code', $itemCode)
            ->first();

        if (! $model instanceof CodebookItemModel) {
            throw CodebookException::itemNotFound($setCode, $itemCode);
        }

        $model->delete();
    }

    private function mapSet(CodebookSetModel $model): CodebookSetRecord
    {
        $rawMeta = $model->metadata;
        $metadata = is_array($rawMeta) ? $rawMeta : null;
        $createdAt = $model->getAttribute('created_at');
        $updatedAt = $model->getAttribute('updated_at');

        return new CodebookSetRecord(
            id: (int) $model->id,
            code: (string) $model->code,
            name: (string) $model->name,
            description: is_string($model->description) ? $model->description : null,
            isActive: (bool) $model->is_active,
            metadata: $metadata,
            createdAt: $createdAt !== null ? (string) $createdAt : null,
            updatedAt: $updatedAt !== null ? (string) $updatedAt : null,
        );
    }

    private function mapItem(CodebookItemModel $model, string $setCode): CodebookItemRecord
    {
        $rawMeta = $model->metadata;
        $metadata = is_array($rawMeta) ? $rawMeta : null;
        $createdAt = $model->getAttribute('created_at');
        $updatedAt = $model->getAttribute('updated_at');

        return new CodebookItemRecord(
            id: (int) $model->id,
            setId: (int) $model->set_id,
            setCode: $setCode,
            code: (string) $model->code,
            label: (string) $model->label,
            description: is_string($model->description) ? $model->description : null,
            sortOrder: (int) $model->sort_order,
            isActive: (bool) $model->is_active,
            metadata: $metadata,
            createdAt: $createdAt !== null ? (string) $createdAt : null,
            updatedAt: $updatedAt !== null ? (string) $updatedAt : null,
        );
    }

    private function findSetModelForUpdate(string $code): ?CodebookSetModel
    {
        $query = CodebookSetModel::query()->where('code', $code);
        $driver = strtolower($this->database->connection()->getDriverName());

        if (in_array($driver, ['pgsql', 'mysql', 'mariadb', 'sqlsrv'], true)) {
            $query->lockForUpdate();
        }

        $model = $query->first();

        return $model instanceof CodebookSetModel ? $model : null;
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $message = strtolower($exception->getMessage());

        return $sqlState === '23505'
            || ($sqlState === '23000' && (str_contains($message, 'unique') || str_contains($message, 'duplicate')));
    }
}
