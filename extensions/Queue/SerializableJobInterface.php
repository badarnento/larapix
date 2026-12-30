<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue;

use Larapix\Core\Contracts\ContainerInterface;

/**
 * Contract for jobs dispatched to persistent queue drivers (`database`, `redis`).
 *
 * Uses explicit JSON-only payloads rather than PHP serialize()/unserialize() to prevent
 * object-injection vulnerabilities and allow worker-side Dependency Injection via `$container`.
 */
interface SerializableJobInterface extends JobInterface
{
    /**
     * Returns a JSON-serializable associative array describing this job's state.
     * Never include raw secrets, passwords, or access tokens in queue payloads.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array;

    /**
     * Reconstructs the job inside a queue worker using its persisted payload and DI container.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function fromPayload(array $payload, ContainerInterface $container): static;
}
