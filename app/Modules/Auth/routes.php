<?php

declare(strict_types=1);

use App\Modules\Auth\Http\AuthController;
use App\Modules\Auth\Http\CookieIssuanceOriginMiddleware;
use App\Modules\Auth\Http\RefreshCookieOriginMiddleware;
use Larapix\Core\Http\Router;

return static function (Router $router): void {
    $router->prefix('api/v1/auth')->name('api.v1.auth.')->group(static function (Router $router): void {
        $router->post('/login', [AuthController::class, 'login'])
            ->middleware([CookieIssuanceOriginMiddleware::class, 'throttle:10,60,email'])
            ->name('login');

        $router->post('/send-otp', [AuthController::class, 'sendOtp'])
            ->middleware(['throttle:10,60,email'])
            ->name('send-otp');

        $router->post('/verify-otp', [AuthController::class, 'verifyOtp'])
            ->middleware([CookieIssuanceOriginMiddleware::class, 'throttle:10,60,email'])
            ->name('verify-otp');

        $router->post('/refresh', [AuthController::class, 'refresh'])
            ->middleware([RefreshCookieOriginMiddleware::class, 'throttle:20,60'])
            ->name('refresh');

        $router->post('/logout', [AuthController::class, 'logout'])
            ->middleware([RefreshCookieOriginMiddleware::class, 'throttle:20,60'])
            ->name('logout');

        $router->middleware(['auth'])->group(static function (Router $router): void {
            $router->get('/me', [AuthController::class, 'me'])->name('me');
            $router->post('/logout-all', [AuthController::class, 'logoutAll'])->name('logout-all');
            $router->post('/change-password', [AuthController::class, 'changePassword'])
                ->middleware(['throttle:5,60'])
                ->name('change-password');

            $router->middleware(['permission:roles.manage'])->group(static function (Router $router): void {
                $router->get('/roles', [AuthController::class, 'roles'])->name('roles.index');
                $router->put('/users/{id}/roles', [AuthController::class, 'syncUserRoles'])->name('users.roles.sync');
            });
        });
    });
};
