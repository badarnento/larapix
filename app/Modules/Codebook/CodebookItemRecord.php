<?php

declare(strict_types=1);

namespace App\Modules\Codebook;

final readonly class CodebookItemRecord
{
    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function __construct(
        public int $id,
        public int $setId,
        public string $setCode,
        public string $code,
        public string $label,
        public ?string $description,
        public int $sortOrder,
        public bool $isActive,
        public ?array $metadata,
        public ?string $createdAt,
        public ?string $updatedAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : null;

        return new self(
            id: is_numeric($data['id'] ?? null) ? (int) $data['id'] : 0,
            setId: is_numeric($data['set_id'] ?? null) ? (int) $data['set_id'] : 0,
            setCode: is_string($data['set_code'] ?? null) ? $data['set_code'] : '',
            code: is_string($data['code'] ?? null) ? $data['code'] : '',
            label: is_string($data['label'] ?? null) ? $data['label'] : '',
            description: is_string($data['description'] ?? null) ? $data['description'] : null,
            sortOrder: is_numeric($data['sort_order'] ?? null) ? (int) $data['sort_order'] : 0,
            isActive: (bool) ($data['is_active'] ?? true),
            metadata: $metadata,
            createdAt: is_string($data['created_at'] ?? null) ? $data['created_at'] : null,
            updatedAt: is_string($data['updated_at'] ?? null) ? $data['updated_at'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'set_id' => $this->setId,
            'set_code' => $this->setCode,
            'code' => $this->code,
            'label' => $this->label,
            'description' => $this->description,
            'sort_order' => $this->sortOrder,
            'is_active' => $this->isActive,
            'metadata' => $this->metadata,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
