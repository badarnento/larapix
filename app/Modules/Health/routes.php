<?php

declare(strict_types=1);

use App\Modules\Health\Http\HealthController;
use Larapix\Core\Http\Router;

return static function (Router $router): void {
    $router->get('/', [HealthController::class, 'root'])->name('root');

    $router->prefix('api/v1')->name('api.v1.')->group(static function (Router $router): void {
        $router->get('/health', HealthController::class)->name('health');
        $router->get('/health/ready', [HealthController::class, 'readiness'])->name('health.ready');
    });
};
