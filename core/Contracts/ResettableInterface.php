<?php

declare(strict_types=1);

namespace Larapi\Core\Contracts;

/**
 * Implemented by any singleton service that holds per-request state and must
 * be cleanly reset at the end of every request (essential for FrankenPHP Worker Mode).
 */
interface ResettableInterface
{
    public function reset(): void;
}
