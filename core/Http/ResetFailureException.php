<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use RuntimeException;
use Throwable;

final class ResetFailureException extends RuntimeException
{
    /**
     * @param  non-empty-list<Throwable>  $failures
     */
    public function __construct(
        private readonly array $failures,
    ) {
        $messages = array_map(
            static fn(Throwable $e): string => $e::class . ': ' . $e->getMessage(),
            $failures,
        );

        parent::__construct(
            'One or more services failed to reset cleanly: ' . implode('; ', $messages),
            0,
            $failures[0],
        );
    }

    /**
     * @return non-empty-list<Throwable>
     */
    public function failures(): array
    {
        return $this->failures;
    }
}
