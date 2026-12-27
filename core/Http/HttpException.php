<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use RuntimeException;
use Throwable;

class HttpException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $errors
     * @param  array<string, string>  $headers
     */
    public function __construct(
        private readonly int $statusCode,
        string $message = '',
        private readonly ?array $errors = null,
        private readonly array $headers = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function errors(): ?array
    {
        return $this->errors;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }
}
