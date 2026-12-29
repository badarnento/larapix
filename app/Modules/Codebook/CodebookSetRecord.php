<?php

declare(strict_types=1);

namespace App\Modules\Codebook;

final readonly class CodebookSetRecord
{
    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function __construct(
        public int $id,
        public string $code,
        public string $name,
        public ?string $description,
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
            code: is_string($data['code'] ?? null) ? $data['code'] : '',
            name: is_string($data['name'] ?? null) ? $data['name'] : '',
            description: is_string($data['description'] ?? null) ? $data['description'] : null,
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
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'is_active' => $this->isActive,
            'metadata' => $this->metadata,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
