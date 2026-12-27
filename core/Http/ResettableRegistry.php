<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use Larapix\Core\Contracts\ResettableInterface;
use Throwable;

final class ResettableRegistry
{
    /** @var array<int, ResettableInterface> */
    private array $services = [];

    public function register(ResettableInterface $service): void
    {
        $this->services[spl_object_id($service)] = $service;
    }

    /**
     * Attempts every registered reset even if one throws, then surfaces all failures
     * so persistent runtimes can retire a compromised worker cleanly.
     */
    public function resetAll(): void
    {
        /** @var list<Throwable> $failures */
        $failures = [];

        foreach ($this->services as $service) {
            try {
                $service->reset();
            } catch (Throwable $exception) {
                $failures[] = $exception;
            }
        }

        if ($failures !== []) {
            throw new ResetFailureException($failures);
        }
    }

    public function count(): int
    {
        return count($this->services);
    }
}
