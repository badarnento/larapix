<?php

declare(strict_types=1);

use App\Modules\SystemSettings\Http\SystemSettingsController;
use Larapix\Core\Http\Router;

return static function (Router $router): void {
    $router->prefix('api/v1/settings')
        ->name('api.v1.settings.')
        ->group(static function (Router $router): void {
            // Public, non-encrypted settings only (strictly throttled)
            $router->middleware(['throttle:60,60'])
                ->group(static function (Router $router): void {
                    $router->get('/public', [SystemSettingsController::class, 'publicIndex'])->name('public');
                });

            // Protected administrative read endpoints
            $router->middleware(['auth', 'permission:settings.read'])
                ->group(static function (Router $router): void {
                    $router->get('/', [SystemSettingsController::class, 'index'])->name('index');
                    $router->get('/{group}/{key}', [SystemSettingsController::class, 'show'])->name('show');
                });

            // Protected administrative write endpoints
            $router->middleware(['auth', 'permission:settings.manage'])
                ->group(static function (Router $router): void {
                    $router->put('/{group}/{key}', [SystemSettingsController::class, 'upsert'])->name('upsert');
                    $router->delete('/{group}/{key}', [SystemSettingsController::class, 'destroy'])->name('destroy');
                });
        });
};
