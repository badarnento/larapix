<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails\Http;

use App\Modules\AuditTrails\AuditTrailRecord;
use App\Modules\AuditTrails\AuditTrailRepository;
use Illuminate\Http\JsonResponse;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\PageParams;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;

/**
 * Append-only read API for audit history.
 * Exposes GET endpoints exclusively; mutations and deletions are disallowed.
 */
final class AuditTrailController
{
    public function __construct(
        private readonly AuditTrailRepository $repository,
        private readonly RequestContext $context,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $page = PageParams::fromRequest($request);

        /** @var array{module?: string, entity_type?: string, entity_id?: string, event?: string, actor_id?: string, request_id?: string, from?: string, to?: string} $filters */
        $filters = [];

        foreach (['module', 'entity_type', 'entity_id', 'event', 'actor_id', 'request_id', 'from', 'to'] as $key) {
            $value = $request->query->get($key);

            if (is_string($value) && trim($value) !== '') {
                $filters[$key] = trim($value);
            }
        }

        $result = $this->repository->paginate($filters, $page->perPage, $page->offset());
        $items = array_map(
            static fn(AuditTrailRecord $record): array => $record->toArray(),
            $result['items'],
        );

        return ApiResponse::paginated(
            items: $items,
            total: $result['total'],
            page: $page,
            message: 'Audit trails retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function show(string $id): JsonResponse
    {
        if (! ctype_digit($id)) {
            return ApiResponse::notFound('Audit trail record not found.', $this->context->requestId());
        }

        $record = $this->repository->findById((int) $id);

        if ($record === null) {
            return ApiResponse::notFound('Audit trail record not found.', $this->context->requestId());
        }

        return ApiResponse::success(
            data: $record->toArray(),
            message: 'Audit trail record retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }
}
