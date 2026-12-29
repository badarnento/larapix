<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails;

final readonly class AuditTrailRecord
{
    /**
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     */
    public function __construct(
        public int $id,
        public string $eventId,
        public string $module,
        public string $entityType,
        public string $entityId,
        public string $event,
        public array $oldValues,
        public array $newValues,
        public string $actorType,
        public ?string $actorId,
        public ?string $requestId,
        public ?string $ipAddress,
        public ?string $userAgent,
        public string $occurredAt,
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
            'old_values' => $this->oldValues,
            'new_values' => $this->newValues,
            'actor_type' => $this->actorType,
            'actor_id' => $this->actorId,
            'request_id' => $this->requestId,
            'ip_address' => $this->ipAddress,
            'user_agent' => $this->userAgent,
            'occurred_at' => $this->occurredAt,
            'created_at' => $this->createdAt,
        ];
    }
}
