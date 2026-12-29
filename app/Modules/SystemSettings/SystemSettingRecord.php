<?php

declare(strict_types=1);

namespace App\Modules\SystemSettings;

final readonly class SystemSettingRecord
{
    public const MASKED_VALUE = '[ENCRYPTED]';

    public function __construct(
        public int $id,
        public string $group,
        public string $key,
        public mixed $value,
        public SystemSettingType $valueType,
        public ?string $description,
        public bool $isPublic,
        public bool $isEncrypted,
        public int $revision,
        public ?string $updatedBy,
        public ?string $createdAt,
        public ?string $updatedAt,
    ) {}

    /**
     * Serializes for administrative API responses (always masking encrypted values).
     *
     * @return array<string, mixed>
     */
    public function toAdminArray(): array
    {
        return [
            'id' => $this->id,
            'group' => $this->group,
            'key' => $this->key,
            'value' => $this->isEncrypted ? self::MASKED_VALUE : $this->value,
            'value_type' => $this->valueType->value,
            'description' => $this->description,
            'is_public' => $this->isPublic,
            'is_encrypted' => $this->isEncrypted,
            'revision' => $this->revision,
            'updated_by' => $this->updatedBy,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }

    /**
     * Serializes for public API responses (only non-encrypted public settings).
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'group' => $this->group,
            'key' => $this->key,
            'value' => $this->value,
            'value_type' => $this->valueType->value,
            'description' => $this->description,
        ];
    }
}
