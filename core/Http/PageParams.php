<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

/**
 * Validated, clamped pagination parameters parsed from HTTP query strings.
 */
final readonly class PageParams
{
    public function __construct(
        public int $page,
        public int $perPage,
    ) {}

    public static function fromRequest(Request $request, int $defaultPerPage = 20, int $maxPerPage = 100): self
    {
        $page = max(1, $request->integer('page', 1));
        $rawPerPage = $request->query->has('per_page')
            ? $request->integer('per_page', $defaultPerPage)
            : $request->integer('limit', $defaultPerPage);

        $perPage = max(1, min($maxPerPage, $rawPerPage));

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
}
