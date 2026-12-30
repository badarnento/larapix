<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Extensions\Queue\SerializableJobInterface;
use RuntimeException;

final class SampleSerializableJob implements SerializableJobInterface
{
    /** @var list<string> */
    public static array $executed = [];

    public static bool $shouldFail = false;

    public function __construct(
        private readonly string $label,
    ) {}

    public function toPayload(): array
    {
        return ['label' => $this->label];
    }

    public static function fromPayload(array $payload, ContainerInterface $container): static
    {
        $label = is_string($payload['label'] ?? null) ? $payload['label'] : 'unknown';

        return new self($label);
    }

    public function handle(): void
    {
        if (self::$shouldFail) {
            throw new RuntimeException('Simulated failure for ' . $this->label . ' Bearer secretTok99');
        }

        self::$executed[] = $this->label;
    }
}
