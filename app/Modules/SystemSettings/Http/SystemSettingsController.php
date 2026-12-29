<?php

declare(strict_types=1);

namespace App\Modules\SystemSettings\Http;

use App\Modules\SystemSettings\SystemSettingRecord;
use App\Modules\SystemSettings\SystemSettingsException;
use App\Modules\SystemSettings\SystemSettingsService;
use Illuminate\Http\JsonResponse;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\PageParams;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;

/**
 * Thin HTTP controller for SystemSettings management and public settings exposure.
 */
final class SystemSettingsController
{
    public function __construct(
        private readonly SystemSettingsService $settings,
        private readonly RequestContext $context,
        private readonly ?ConfigInterface $config = null,
    ) {}

    public function publicIndex(): JsonResponse
    {
        $items = array_map(
            static fn(SystemSettingRecord $record): array => $record->toPublicArray(),
            $this->settings->listPublic(),
        );

        return ApiResponse::success(
            data: $items,
            message: 'Public settings retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function index(Request $request): JsonResponse
    {
        $maxPerPage = $this->config?->int('http.pagination.max_per_page', 100) ?? 100;
        $maxOffset = $this->config?->int('http.pagination.max_offset', PageParams::DEFAULT_MAX_OFFSET) ?? PageParams::DEFAULT_MAX_OFFSET;
        $page = PageParams::fromRequest($request, defaultPerPage: 20, maxPerPage: $maxPerPage, maxOffset: $maxOffset);

        $rawGroup = $request->query->get('group');
        $group = is_string($rawGroup) && trim($rawGroup) !== '' ? trim($rawGroup) : null;

        $rawPublic = $request->query->get('is_public');
        $isPublic = null;

        if (is_string($rawPublic) && $rawPublic !== '') {
            $normalized = strtolower(trim($rawPublic));
            if (in_array($normalized, ['1', 'true'], true)) {
                $isPublic = true;
            } elseif (in_array($normalized, ['0', 'false'], true)) {
                $isPublic = false;
            }
        }

        try {
            $result = $this->settings->paginate($page->perPage, $page->offset(), $group, $isPublic);
        } catch (SystemSettingsException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        return ApiResponse::paginated(
            items: array_map(static fn(SystemSettingRecord $r): array => $r->toAdminArray(), $result['items']),
            total: $result['total'],
            page: $page,
            message: 'System settings retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function show(string $group, string $key): JsonResponse
    {
        try {
            $record = $this->settings->getOrFail($group, $key, decrypt: false);
        } catch (SystemSettingsException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        return ApiResponse::success(
            data: $record->toAdminArray(),
            message: 'System setting retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function upsert(string $group, string $key, UpsertSystemSettingRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $record = $this->settings->set(
                group: $group,
                key: $key,
                value: $data['value'] ?? null,
                type: is_string($data['value_type'] ?? null) ? $data['value_type'] : 'string',
                description: is_string($data['description'] ?? null) ? $data['description'] : null,
                descriptionProvided: array_key_exists('description', $data),
                isPublic: array_key_exists('is_public', $data) ? (bool) $data['is_public'] : null,
                isEncrypted: array_key_exists('is_encrypted', $data) ? (bool) $data['is_encrypted'] : null,
                allowEncryptionDowngrade: array_key_exists('allow_encryption_downgrade', $data) ? (bool) $data['allow_encryption_downgrade'] : false,
            );
        } catch (SystemSettingsException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        return ApiResponse::success(
            data: $record->toAdminArray(),
            message: 'System setting saved successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function destroy(string $group, string $key): JsonResponse
    {
        try {
            $this->settings->delete($group, $key);
        } catch (SystemSettingsException $exception) {
            return ApiResponse::error($exception->getMessage(), $exception->statusCode, requestId: $this->context->requestId());
        }

        return ApiResponse::success(
            data: null,
            message: 'System setting deleted successfully',
            requestId: $this->context->requestId(),
        );
    }
}
