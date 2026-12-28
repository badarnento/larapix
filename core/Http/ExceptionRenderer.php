<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Larapix\Core\Extension\ExtensionNotEnabledException;
use PDOException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Converts uncaught exceptions into sanitized, consistent ApiResponse instances.
 * Never leaks stack traces, SQL queries, secrets, or internal file paths in production.
 */
final class ExceptionRenderer
{
    public function __construct(
        private readonly RequestContext $context,
        private readonly LoggerInterface $logger,
        private readonly bool $debug = false,
    ) {}

    public function render(Throwable $exception): Response
    {
        $requestId = $this->context->requestId();

        if ($exception instanceof ValidationException) {
            return ApiResponse::validationError(
                errors: $exception->errors(),
                message: 'Validation failed',
                requestId: $requestId,
            );
        }

        if ($exception instanceof HttpException) {
            $status = $exception->statusCode();

            if ($status >= 500) {
                $this->logException($exception);
            }

            $message = ($status >= 500 && ! $this->debug)
                ? 'Internal server error'
                : ($exception->getMessage() !== '' ? $exception->getMessage() : $this->defaultStatusMessage($status));

            $errors = ($status >= 500 && ! $this->debug) ? null : $exception->errors();

            return ApiResponse::error(
                message: $message,
                status: $status,
                errors: $errors,
                requestId: $requestId,
                headers: $exception->headers(),
            );
        }

        if ($exception instanceof HttpExceptionInterface) {
            $status = $exception->getStatusCode();

            if ($status >= 500) {
                $this->logException($exception);
            }

            $message = ($status >= 500 && ! $this->debug)
                ? 'Internal server error'
                : ($exception->getMessage() !== '' ? $exception->getMessage() : $this->defaultStatusMessage($status));

            /** @var array<string, string> $headers */
            $headers = [];
            foreach ($exception->getHeaders() as $key => $value) {
                if (is_string($key) && is_string($value)) {
                    $headers[$key] = $value;
                }
            }

            return ApiResponse::error(
                message: $message,
                status: $status,
                requestId: $requestId,
                headers: $headers,
            );
        }

        if ($exception instanceof ExtensionNotEnabledException) {
            $this->logException($exception);

            return ApiResponse::error(
                message: $this->debug ? $exception->getMessage() : 'Service unavailable',
                status: Response::HTTP_SERVICE_UNAVAILABLE,
                requestId: $requestId,
            );
        }

        $this->logException($exception);

        if ($this->debug) {
            return ApiResponse::error(
                message: $exception->getMessage() !== '' ? $exception->getMessage() : 'Internal server error',
                status: Response::HTTP_INTERNAL_SERVER_ERROR,
                errors: [
                    'exception' => $exception::class,
                ],
                requestId: $requestId,
            );
        }

        return ApiResponse::serverError('Internal server error', $requestId);
    }

    private function logException(Throwable $exception): void
    {
        if ($exception instanceof QueryException || $exception instanceof PDOException) {
            $sqlState = is_array($exception->errorInfo ?? null) && isset($exception->errorInfo[0])
                ? (string) $exception->errorInfo[0]
                : (string) $exception->getCode();

            $this->logger->error('Database query failed.', [
                'exception' => $exception::class,
                'sqlstate' => $sqlState,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            return;
        }

        $this->logger->error($exception->getMessage(), [
            'exception' => $exception::class,
            'code' => $exception->getCode(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ]);
    }

    private function defaultStatusMessage(int $status): string
    {
        return Response::$statusTexts[$status] ?? 'Error';
    }
}
