<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails;

final readonly class AuditOutboxRecord
{
    public function __construct(
        public int $id,
        public string $eventId,
        public string $module,
        public string $entityType,
        public string $entityId,
        public string $event,
        public string $status,
        public int $attempts,
        public int $maxAttempts,
        public string $availableAt,
        public ?string $lockedAt,
        public ?string $lockedBy,
        public ?string $processedAt,
        public ?string $lastError,
        public string $createdAt,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->eventId,
            'module' => $this->module,
            'entity_type' => $this->entityType,
            'entity_id' => $this->entityId,
            'event' => $this->event,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'max_attempts' => $this->maxAttempts,
            'available_at' => $this->availableAt,
            'locked_at' => $this->lockedAt,
            'locked_by' => $this->lockedBy,
            'processed_at' => $this->processedAt,
            'last_error' => $this->lastError,
            'created_at' => $this->createdAt,
        ];
    }
}
