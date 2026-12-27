<?php

declare(strict_types=1);

namespace Larapi\Core\Http;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Standardized API response factory enforcing Larapi's JSON envelope,
 * RFC 9110 empty 204 responses, and raw response escape hatches.
 */
final class ApiResponse
{
    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, string>  $headers
     */
    public static function success(
        mixed $data = null,
        string $message = 'OK',
        int $status = Response::HTTP_OK,
        ?string $requestId = null,
        array $meta = [],
        array $headers = [],
    ): JsonResponse {
        $resolvedMeta = self::buildMeta($requestId, $meta);

        $payload = [
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => $resolvedMeta,
        ];

        return self::jsonResponse($payload, $status, $requestId, $headers);
    }

    /**
     * Standardized paginated JSON response placing pagination info under `meta.pagination`.
     *
     * @param  list<mixed>  $items
     * @param  array<string, mixed>  $meta
     * @param  array<string, string>  $headers
     */
    public static function paginated(
        array $items,
        int $total,
        PageParams $page,
        string $message = 'OK',
        ?string $requestId = null,
        array $meta = [],
        array $headers = [],
    ): JsonResponse {
        $meta['pagination'] = $page->toMeta($total);

        return self::success($items, $message, Response::HTTP_OK, $requestId, $meta, $headers);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, string>  $headers
     */
    public static function created(
        mixed $data = null,
        string $message = 'Resource created successfully',
        ?string $requestId = null,
        array $meta = [],
        array $headers = [],
    ): JsonResponse {
        return self::success($data, $message, Response::HTTP_CREATED, $requestId, $meta, $headers);
    }

    /**
     * RFC 9110 compliant 204 No Content response (strictly empty body).
     *
     * @param  array<string, string>  $headers
     */
    public static function noContent(?string $requestId = null, array $headers = []): Response
    {
        $response = new Response('', Response::HTTP_NO_CONTENT, $headers);

        if ($requestId !== null && $requestId !== '') {
            $response->headers->set('X-Request-Id', $requestId);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>|null  $errors
     * @param  array<string, mixed>  $meta
     * @param  array<string, string>  $headers
     */
    public static function error(
        string $message = 'Error',
        int $status = Response::HTTP_BAD_REQUEST,
        ?array $errors = null,
        ?string $requestId = null,
        array $meta = [],
        array $headers = [],
    ): JsonResponse {
        $payload = [
            'success' => false,
            'message' => $message,
        ];

        if ($errors !== null) {
            $payload['errors'] = $errors;
        }

        $payload['meta'] = self::buildMeta($requestId, $meta);

        return self::jsonResponse($payload, $status, $requestId, $headers);
    }

    /**
     * @param  array<string, mixed>  $errors
     * @param  array<string, string>  $headers
     */
    public static function validationError(
        array $errors,
        string $message = 'Validation failed',
        ?string $requestId = null,
        array $headers = [],
    ): JsonResponse {
        return self::error($message, Response::HTTP_UNPROCESSABLE_ENTITY, $errors, $requestId, [], $headers);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public static function unauthorized(
        string $message = 'Unauthorized',
        ?string $requestId = null,
        array $headers = [],
    ): JsonResponse {
        return self::error($message, Response::HTTP_UNAUTHORIZED, null, $requestId, [], $headers);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public static function forbidden(
        string $message = 'Forbidden',
        ?string $requestId = null,
        array $headers = [],
    ): JsonResponse {
        return self::error($message, Response::HTTP_FORBIDDEN, null, $requestId, [], $headers);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public static function notFound(
        string $message = 'Resource not found',
        ?string $requestId = null,
        array $headers = [],
    ): JsonResponse {
        return self::error($message, Response::HTTP_NOT_FOUND, null, $requestId, [], $headers);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public static function serverError(
        string $message = 'Internal server error',
        ?string $requestId = null,
        array $headers = [],
    ): JsonResponse {
        return self::error($message, Response::HTTP_INTERNAL_SERVER_ERROR, null, $requestId, [], $headers);
    }

    /**
     * Direct HTTP response escape hatch for downloads, streaming, binary, or webhooks.
     *
     * @param  array<string, string>  $headers
     */
    public static function raw(
        string $content,
        int $status = Response::HTTP_OK,
        array $headers = [],
        ?string $requestId = null,
    ): Response {
        $response = new Response($content, $status, $headers);

        if ($requestId !== null && $requestId !== '') {
            $response->headers->set('X-Request-Id', $requestId);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private static function buildMeta(?string $requestId, array $meta): array
    {
        if ($requestId !== null && $requestId !== '') {
            $meta['request_id'] = $requestId;
        }

        return $meta;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    private static function jsonResponse(
        array $payload,
        int $status,
        ?string $requestId,
        array $headers,
    ): JsonResponse {
        $response = new JsonResponse($payload, $status, $headers);

        if ($requestId !== null && $requestId !== '') {
            $response->headers->set('X-Request-Id', $requestId);
        }

        return $response;
    }
}
