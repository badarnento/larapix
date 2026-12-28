<?php

declare(strict_types=1);

use App\Modules\User\Http\UserController;
use Larapix\Core\Http\Router;

return static function (Router $router): void {
    $router->prefix('api/v1/users')->name('api.v1.users.')->group(static function (Router $router): void {
        $router->middleware(['auth'])->group(static function (Router $router): void {
            $router->get('/', [UserController::class, 'index'])
                ->middleware(['permission:users.read'])
                ->name('index');

            $router->post('/', [UserController::class, 'store'])
                ->middleware(['permission:users.write', 'throttle:20,60'])
                ->name('store');

            $router->get('/{id}', [UserController::class, 'show'])
                ->middleware(['permission:users.read'])
                ->name('show');

            $router->put('/{id}', [UserController::class, 'update'])
                ->middleware(['permission:users.write'])
                ->name('update');

            $router->delete('/{id}', [UserController::class, 'destroy'])
                ->middleware(['permission:users.delete'])
                ->name('destroy');
        });
    });
};
