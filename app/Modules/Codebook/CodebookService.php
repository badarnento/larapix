<?php

declare(strict_types=1);

namespace App\Modules\Codebook;

use Larapix\Core\Database\DatabaseManager;

/**
 * Application service for Codebook reference data management and cached lookups.
 *
 * Every mutation executes inside a database transaction (ensuring atomic AuditTrails
 * outbox writes when auditing is enabled) and invalidates shared cache entries after commit.
 */
final class CodebookService
{
    private const CODE_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    public function __construct(
        private readonly CodebookRepository $repository,
        private readonly CodebookCache $cache,
        private readonly DatabaseManager $database,
    ) {}

    /**
     * @return array{items: list<CodebookSetRecord>, total: int}
     */
    public function paginateSets(int $limit = 20, int $offset = 0, ?bool $isActive = null, ?string $search = null): array
    {
        return $this->repository->paginateSets($limit, $offset, $isActive, $search);
    }

    public function getSet(string $code): CodebookSetRecord
    {
        $normalized = $this->normalizeCode($code, 'set code');

        // Bypass shared cache while inside an active DB transaction so uncommitted writes never leak to other requests.
        if ($this->database->inTransaction()) {
            return $this->repository->findSetByCode($normalized)
                ?? throw CodebookException::setNotFound($normalized);
        }

        $cached = $this->cache->rememberSet($normalized, function () use ($normalized): ?array {
            $record = $this->repository->findSetByCode($normalized);

            return $record?->toArray();
        });

        if ($cached === null) {
            throw CodebookException::setNotFound($normalized);
        }

        return CodebookSetRecord::fromArray($cached);
    }

    /**
     * Cached reference lookup for a codebook set's items ordered by sort_order, code.
     *
     * @return list<CodebookItemRecord>
     */
    public function lookupItems(string $setCode, bool $activeOnly = true): array
    {
        $normalized = $this->normalizeCode($setCode, 'set code');

        if ($this->database->inTransaction()) {
            return $this->repository->listItemsBySetCode($normalized, $activeOnly);
        }

        $cached = $this->cache->rememberSetItems($normalized, $activeOnly, function () use ($normalized, $activeOnly): array {
            return array_map(
                static fn(CodebookItemRecord $item): array => $item->toArray(),
                $this->repository->listItemsBySetCode($normalized, $activeOnly),
            );
        });

        $records = [];

        foreach ($cached as $row) {
            $records[] = CodebookItemRecord::fromArray($row);
        }

        return $records;
    }

    public function lookupItem(string $setCode, string $itemCode, bool $activeOnly = false): CodebookItemRecord
    {
        $normalizedSet = $this->normalizeCode($setCode, 'set code');
        $normalizedItem = $this->normalizeCode($itemCode, 'item code');

        foreach ($this->lookupItems($normalizedSet, $activeOnly) as $item) {
            if ($item->code === $normalizedItem) {
                return $item;
            }
        }

        throw CodebookException::itemNotFound($normalizedSet, $normalizedItem);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function createSet(
        string $code,
        string $name,
        ?string $description = null,
        bool $isActive = true,
        ?array $metadata = null,
    ): CodebookSetRecord {
        $normalized = $this->normalizeCode($code, 'set code');

        return $this->database->transaction(function () use ($normalized, $name, $description, $isActive, $metadata): CodebookSetRecord {
            $record = $this->repository->createSet(
                code: $normalized,
                name: trim($name),
                description: $description !== null ? trim($description) : null,
                isActive: $isActive,
                metadata: $metadata,
            );

            $this->database->afterCommit(fn() => $this->cache->forgetSet($normalized));

            return $record;
        });
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function updateSet(
        string $code,
        ?string $name = null,
        ?string $description = null,
        bool $descriptionProvided = false,
        ?bool $isActive = null,
        ?array $metadata = null,
        bool $metadataProvided = false,
    ): CodebookSetRecord {
        $normalized = $this->normalizeCode($code, 'set code');

        return $this->database->transaction(function () use ($normalized, $name, $description, $descriptionProvided, $isActive, $metadata, $metadataProvided): CodebookSetRecord {
            $record = $this->repository->updateSet(
                code: $normalized,
                name: $name !== null ? trim($name) : null,
                description: $description !== null ? trim($description) : null,
                descriptionProvided: $descriptionProvided,
                isActive: $isActive,
                metadata: $metadata,
                metadataProvided: $metadataProvided,
            );

            $this->database->afterCommit(fn() => $this->cache->forgetSet($normalized));

            return $record;
        });
    }

    public function deleteSet(string $code): void
    {
        $normalized = $this->normalizeCode($code, 'set code');

        $this->database->transaction(function () use ($normalized): void {
            $this->repository->deleteSet($normalized);
            $this->database->afterCommit(fn() => $this->cache->forgetSet($normalized));
        });
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function createItem(
        string $setCode,
        string $itemCode,
        string $label,
        ?string $description = null,
        int $sortOrder = 0,
        bool $isActive = true,
        ?array $metadata = null,
    ): CodebookItemRecord {
        $normalizedSet = $this->normalizeCode($setCode, 'set code');
        $normalizedItem = $this->normalizeCode($itemCode, 'item code');

        return $this->database->transaction(function () use ($normalizedSet, $normalizedItem, $label, $description, $sortOrder, $isActive, $metadata): CodebookItemRecord {
            $record = $this->repository->createItem(
                setCode: $normalizedSet,
                itemCode: $normalizedItem,
                label: trim($label),
                description: $description !== null ? trim($description) : null,
                sortOrder: $sortOrder,
                isActive: $isActive,
                metadata: $metadata,
            );

            $this->database->afterCommit(fn() => $this->cache->forgetSet($normalizedSet));

            return $record;
        });
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function updateItem(
        string $setCode,
        string $itemCode,
        ?string $label = null,
        ?string $description = null,
        bool $descriptionProvided = false,
        ?int $sortOrder = null,
        ?bool $isActive = null,
        ?array $metadata = null,
        bool $metadataProvided = false,
    ): CodebookItemRecord {
        $normalizedSet = $this->normalizeCode($setCode, 'set code');
        $normalizedItem = $this->normalizeCode($itemCode, 'item code');

        return $this->database->transaction(function () use ($normalizedSet, $normalizedItem, $label, $description, $descriptionProvided, $sortOrder, $isActive, $metadata, $metadataProvided): CodebookItemRecord {
            $record = $this->repository->updateItem(
                setCode: $normalizedSet,
                itemCode: $normalizedItem,
                label: $label !== null ? trim($label) : null,
                description: $description !== null ? trim($description) : null,
                descriptionProvided: $descriptionProvided,
                sortOrder: $sortOrder,
                isActive: $isActive,
                metadata: $metadata,
                metadataProvided: $metadataProvided,
            );

            $this->database->afterCommit(fn() => $this->cache->forgetSet($normalizedSet));

            return $record;
        });
    }

    public function deleteItem(string $setCode, string $itemCode): void
    {
        $normalizedSet = $this->normalizeCode($setCode, 'set code');
        $normalizedItem = $this->normalizeCode($itemCode, 'item code');

        $this->database->transaction(function () use ($normalizedSet, $normalizedItem): void {
            $this->repository->deleteItem($normalizedSet, $normalizedItem);
            $this->database->afterCommit(fn() => $this->cache->forgetSet($normalizedSet));
        });
    }

    public function clearCache(?string $setCode = null): void
    {
        if ($setCode !== null && trim($setCode) !== '') {
            $this->cache->forgetSet($this->normalizeCode($setCode, 'set code'));

            return;
        }

        $this->cache->invalidateAll();
    }

    private function normalizeCode(string $code, string $label): string
    {
        $normalized = strtolower(trim($code));

        if (preg_match(self::CODE_PATTERN, $normalized) !== 1) {
            throw CodebookException::invalidCode($label, $code);
        }

        return $normalized;
    }
}
