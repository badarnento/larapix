<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

use RuntimeException;
use Throwable;

final class LifecycleException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly ?LifecycleStage $stage = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function alreadyBooted(): self
    {
        return new self('Application has already been booted.');
    }

    public static function stageFailed(LifecycleStage $stage, Throwable $previous): self
    {
        return new self(
            sprintf('Lifecycle stage %d (%s) failed: %s', $stage->value, $stage->label(), $previous->getMessage()),
            $stage,
            $previous,
        );
    }

    public function stage(): ?LifecycleStage
    {
        return $this->stage;
    }
}
