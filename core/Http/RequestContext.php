<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use Larapix\Core\Application\Uuid;
use Larapix\Core\Contracts\AuthenticatableInterface;
use Larapix\Core\Contracts\ResettableInterface;

/**
 * Holds request-scoped state (request correlation ID, start timestamp,
 * authenticated identity, and arbitrary request attributes).
 *
 * Implements ResettableInterface so persistent runtimes (FrankenPHP Worker Mode)
 * deterministically wipe state in a finally block after every request.
 */
final class RequestContext implements ResettableInterface
{
    private string $requestId;

    private int $startedAtHrTime;

    private ?AuthenticatableInterface $user = null;

    /** @var array<string, mixed> */
    private array $attributes = [];

    public function __construct(?string $requestId = null)
    {
        $this->requestId = $requestId ?? Uuid::generate();
        $this->startedAtHrTime = hrtime(true);
    }

    public function initialize(?string $incomingRequestId = null): void
    {
        $this->requestId = ($incomingRequestId !== null && Uuid::isValid($incomingRequestId))
            ? $incomingRequestId
            : Uuid::generate();
        $this->startedAtHrTime = hrtime(true);
        $this->user = null;
        $this->attributes = [];
    }

    public function requestId(): string
    {
        return $this->requestId;
    }

    public function setUser(?AuthenticatableInterface $user): void
    {
        $this->user = $user;
    }

    public function user(): ?AuthenticatableInterface
    {
        return $this->user;
    }

    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return $this->attributes;
    }

    public function elapsedMilliseconds(): float
    {
        return (hrtime(true) - $this->startedAtHrTime) / 1_000_000;
    }

    public function reset(): void
    {
        $this->requestId = Uuid::generate();
        $this->startedAtHrTime = hrtime(true);
        $this->user = null;
        $this->attributes = [];
    }
}
