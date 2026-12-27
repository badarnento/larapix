<?php

declare(strict_types=1);

namespace App\Modules\Health\Http;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\RequestContext;
use Symfony\Component\HttpFoundation\Response;

final class HealthController
{
    public function __construct(
        private readonly ApplicationInterface $app,
        private readonly RequestContext $context,
        private readonly ?DatabaseManager $database = null,
    ) {}

    public function root(): JsonResponse
    {
        $service = $this->app->config()->string('app.name', 'Larapix');

        return ApiResponse::success(
            data: [
                'service' => $service,
                'status' => 'ok',
            ],
            message: $service . ' API',
            requestId: $this->context->requestId(),
        );
    }

    public function __invoke(): JsonResponse
    {
        return ApiResponse::success(
            data: $this->payload(),
            message: 'Service is healthy',
            requestId: $this->context->requestId(),
        );
    }

    public function readiness(): JsonResponse
    {
        $checkDatabase = $this->app->config()->bool('http.health.check_database', false);
        $data = $this->payload();

        if (! $checkDatabase) {
            $data['ready'] = true;
            $data['checks'] = ['database' => 'skipped'];

            return ApiResponse::success(
                data: $data,
                message: 'Service is ready',
                requestId: $this->context->requestId(),
            );
        }

        $dbHealthy = $this->database !== null && $this->database->ping();

        if (! $dbHealthy) {
            return ApiResponse::error(
                message: 'Service is not ready',
                status: Response::HTTP_SERVICE_UNAVAILABLE,
                errors: ['database' => 'Database connectivity check failed.'],
                requestId: $this->context->requestId(),
            );
        }

        $data['ready'] = true;
        $data['checks'] = ['database' => 'ok'];

        return ApiResponse::success(
            data: $data,
            message: 'Service is ready',
            requestId: $this->context->requestId(),
        );
    }

    /**
     * @return array{status: string, service: string, environment: string, runtime: string, timestamp: string}
     */
    private function payload(): array
    {
        return [
            'status' => 'ok',
            'service' => $this->app->config()->string('app.name', 'Larapix'),
            'environment' => $this->app->environment(),
            'runtime' => $this->app->runtimeMode()->value,
            'timestamp' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ];
    }
}
