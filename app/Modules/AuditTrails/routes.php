<?php

declare(strict_types=1);

use App\Modules\AuditTrails\Http\AuditTrailController;
use Larapix\Core\Http\Router;

return static function (Router $router): void {
    $router->prefix('api/v1/audit-trails')
        ->middleware(['auth', 'permission:audit_trails.read'])
        ->name('api.v1.audit-trails.')
        ->group(static function (Router $router): void {
            $router->get('/', [AuditTrailController::class, 'index'])->name('index');
            $router->get('/{id}', [AuditTrailController::class, 'show'])->name('show');
        });
};
