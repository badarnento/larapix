<?php

declare(strict_types=1);

namespace App\Modules\Codebook\Http;

use App\Modules\Codebook\CodebookException;
use App\Modules\Codebook\CodebookItemRecord;
use App\Modules\Codebook\CodebookService;
use App\Modules\Codebook\CodebookSetRecord;
use Illuminate\Http\JsonResponse;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\PageParams;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;

/**
 * Thin HTTP controller for Codebook reference data lookup and management.
 */
final class CodebookController
{
    public function __construct(
        private readonly CodebookService $codebook,
        private readonly RequestContext $context,
        private readonly ?ConfigInterface $config = null,
    ) {}

    public function indexSets(Request $request): JsonResponse
    {
        $maxPerPage = $this->config?->int('http.pagination.max_per_page', 100) ?? 100;
        $maxOffset = $this->config?->int('http.pagination.max_offset', PageParams::DEFAULT_MAX_OFFSET) ?? PageParams::DEFAULT_MAX_OFFSET;
        $page = PageParams::fromRequest($request, defaultPerPage: 20, maxPerPage: $maxPerPage, maxOffset: $maxOffset);

        $rawActive = $request->query->get('is_active');
        $isActive = null;

        if (is_string($rawActive) && $rawActive !== '') {
            $normalized = strtolower(trim($rawActive));
            if (in_array($normalized, ['1', 'true'], true)) {
                $isActive = true;
            } elseif (in_array($normalized, ['0', 'false'], true)) {
                $isActive = false;
            }
        }

        $rawSearch = $request->query->get('search');
        $search = is_string($rawSearch) && trim($rawSearch) !== '' ? trim($rawSearch) : null;

        $result = $this->codebook->paginateSets($page->perPage, $page->offset(), $isActive, $search);

        return ApiResponse::paginated(
            items: array_map(static fn(CodebookSetRecord $s): array => $s->toArray(), $result['items']),
            total: $result['total'],
            page: $page,
            message: 'Codebook sets retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function showSet(string $code, Request $request): JsonResponse
    {
        $includeInactive = $this->boolQuery($request, 'include_inactive', false);

        try {
            $set = $this->codebook->getSet($code);
            $items = $this->codebook->lookupItems($code, activeOnly: ! $includeInactive);
        } catch (CodebookException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        $payload = $set->toArray();
        $payload['items'] = array_map(static fn(CodebookItemRecord $i): array => $i->toArray(), $items);

        return ApiResponse::success(
            data: $payload,
            message: 'Codebook set retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function storeSet(UpsertCodebookSetRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $set = $this->codebook->createSet(
                code: is_string($data['code'] ?? null) ? $data['code'] : '',
                name: is_string($data['name'] ?? null) ? $data['name'] : '',
                description: is_string($data['description'] ?? null) ? $data['description'] : null,
                isActive: array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : null,
            );
        } catch (CodebookException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        return ApiResponse::created(
            data: $set->toArray(),
            message: 'Codebook set created successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function updateSet(string $code, UpsertCodebookSetRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $set = $this->codebook->updateSet(
                code: $code,
                name: is_string($data['name'] ?? null) ? $data['name'] : null,
                description: is_string($data['description'] ?? null) ? $data['description'] : null,
                descriptionProvided: array_key_exists('description', $data),
                isActive: array_key_exists('is_active', $data) ? (bool) $data['is_active'] : null,
                metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : null,
                metadataProvided: array_key_exists('metadata', $data),
            );
        } catch (CodebookException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        return ApiResponse::success(
            data: $set->toArray(),
            message: 'Codebook set updated successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function destroySet(string $code): JsonResponse
    {
        try {
            $this->codebook->deleteSet($code);
        } catch (CodebookException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        return ApiResponse::success(
            data: null,
            message: 'Codebook set deleted successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function indexItems(string $code, Request $request): JsonResponse
    {
        $includeInactive = $this->boolQuery($request, 'include_inactive', false);

        try {
            $items = $this->codebook->lookupItems($code, activeOnly: ! $includeInactive);
        } catch (CodebookException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        return ApiResponse::success(
            data: array_map(static fn(CodebookItemRecord $i): array => $i->toArray(), $items),
            message: 'Codebook items retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function showItem(string $code, string $itemCode): JsonResponse
    {
        try {
            $item = $this->codebook->lookupItem($code, $itemCode, activeOnly: false);
        } catch (CodebookException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        return ApiResponse::success(
            data: $item->toArray(),
            message: 'Codebook item retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function storeItem(string $code, UpsertCodebookItemRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $item = $this->codebook->createItem(
                setCode: $code,
                itemCode: is_string($data['code'] ?? null) ? $data['code'] : '',
                label: is_string($data['label'] ?? null) ? $data['label'] : '',
                description: is_string($data['description'] ?? null) ? $data['description'] : null,
                sortOrder: is_numeric($data['sort_order'] ?? null) ? (int) $data['sort_order'] : 0,
                isActive: array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : null,
            );
        } catch (CodebookException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        return ApiResponse::created(
            data: $item->toArray(),
            message: 'Codebook item created successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function updateItem(string $code, string $itemCode, UpsertCodebookItemRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $item = $this->codebook->updateItem(
                setCode: $code,
                itemCode: $itemCode,
                label: is_string($data['label'] ?? null) ? $data['label'] : null,
                description: is_string($data['description'] ?? null) ? $data['description'] : null,
                descriptionProvided: array_key_exists('description', $data),
                sortOrder: is_numeric($data['sort_order'] ?? null) ? (int) $data['sort_order'] : null,
                isActive: array_key_exists('is_active', $data) ? (bool) $data['is_active'] : null,
                metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : null,
                metadataProvided: array_key_exists('metadata', $data),
            );
        } catch (CodebookException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        return ApiResponse::success(
            data: $item->toArray(),
            message: 'Codebook item updated successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function destroyItem(string $code, string $itemCode): JsonResponse
    {
        try {
            $this->codebook->deleteItem($code, $itemCode);
        } catch (CodebookException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        return ApiResponse::success(
            data: null,
            message: 'Codebook item deleted successfully',
            requestId: $this->context->requestId(),
        );
    }

    private function boolQuery(Request $request, string $key, bool $default): bool
    {
        $raw = $request->query->get($key);

        if (! is_string($raw) || trim($raw) === '') {
            return $default;
        }

        return in_array(strtolower(trim($raw)), ['1', 'true', 'yes'], true);
    }
}
