<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use Symfony\Component\HttpFoundation\Response;

/**
 * Validated, bounded pagination parameters parsed from HTTP query strings.
 *
 * Prevents integer overflow and deep-OFFSET database exhaustion by validating
 * positive integer bounds and enforcing a configurable maximum offset (default 100,000;
 * prefer cursor/keyset pagination for datasets beyond this threshold).
 */
final readonly class PageParams
{
    public const DEFAULT_MAX_OFFSET = 100000;

    public function __construct(
        public int $page,
        public int $perPage,
    ) {}

    public static function fromRequest(
        Request $request,
        int $defaultPerPage = 20,
        int $maxPerPage = 100,
        int $maxOffset = self::DEFAULT_MAX_OFFSET,
    ): self {
        $boundedMaxPerPage = max(1, $maxPerPage);
        $boundedMaxOffset = max(0, $maxOffset);

        $perPage = self::parsePositiveInt(
            raw: $request->query->has('per_page') ? $request->query->get('per_page') : $request->query->get('limit'),
            default: $defaultPerPage,
            field: $request->query->has('per_page') ? 'per_page' : 'limit',
        );
        $perPage = max(1, min($boundedMaxPerPage, $perPage));

        $page = self::parsePositiveInt(
            raw: $request->query->get('page'),
            default: 1,
            field: 'page',
        );

        // Guard against integer overflow BEFORE multiplying ($page - 1) * $perPage
        $maxPageForInt = intdiv(PHP_INT_MAX, $perPage) + 1;
        $maxPageForOffset = intdiv($boundedMaxOffset, $perPage) + 1;
        $effectiveMaxPage = min($maxPageForInt, $maxPageForOffset);

        if ($page > $effectiveMaxPage) {
            throw new HttpException(
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                message: 'Validation failed',
                errors: [
                    'page' => [sprintf(
                        'The page parameter exceeds the maximum allowed offset (%d). Use filters or cursor pagination for deeper traversal.',
                        $boundedMaxOffset,
                    )],
                ],
            );
        }

        return new self(page: $page, perPage: $perPage);
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    /**
     * @return array{page: int, per_page: int, total: int, last_page: int, has_more: bool}
     */
    public function toMeta(int $total): array
    {
        $safeTotal = max(0, $total);
        $lastPage = max(1, (int) ceil($safeTotal / $this->perPage));

        return [
            'page' => $this->page,
            'per_page' => $this->perPage,
            'total' => $safeTotal,
            'last_page' => $lastPage,
            'has_more' => $this->page < $lastPage,
        ];
    }

    private static function parsePositiveInt(mixed $raw, int $default, string $field): int
    {
        if ($raw === null || $raw === '') {
            return max(1, $default);
        }

        if (is_int($raw)) {
            if ($raw < 1) {
                throw new HttpException(
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                    message: 'Validation failed',
                    errors: [$field => [sprintf('The %s field must be at least 1.', $field)]],
                );
            }

            return $raw;
        }

        if (! is_string($raw)) {
            throw new HttpException(
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                message: 'Validation failed',
                errors: [$field => [sprintf('The %s field must be a positive integer.', $field)]],
            );
        }

        $trimmed = trim($raw);

        if (! ctype_digit($trimmed)) {
            throw new HttpException(
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                message: 'Validation failed',
                errors: [$field => [sprintf('The %s field must be a positive integer.', $field)]],
            );
        }

        $parsed = filter_var($trimmed, FILTER_VALIDATE_INT);

        if (! is_int($parsed) || $parsed < 1) {
            throw new HttpException(
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                message: 'Validation failed',
                errors: [$field => [sprintf('The %s field must be a valid positive integer.', $field)]],
            );
        }

        return $parsed;
    }
}
