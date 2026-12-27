<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Http\JsonResponse;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\RequestContext;

final class ScopedDependencyController
{
    public function __construct(
        private readonly ScopedMarker $marker,
        private readonly RequestContext $context,
    ) {}

    public function __invoke(): JsonResponse
    {
        return ApiResponse::success(
            data: [
                'controller_id' => spl_object_id($this),
                'marker_id' => spl_object_id($this->marker),
            ],
            message: 'OK',
            requestId: $this->context->requestId(),
        );
    }
}
