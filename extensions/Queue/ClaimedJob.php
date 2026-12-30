<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

use Throwable;

final readonly class ClaimedJob
{
    public function __construct(
        public string $id,
        public string $queue,
        public string $jobClass,
        public string $payloadJson,
        public int $attempts,
        public int $maxAttempts,
        public ?string $leaseToken = null,
        public ?JobInterface $job = null,
        public ?Throwable $deserializationError = null,
    ) {}
}
