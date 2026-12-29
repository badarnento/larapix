<?php

declare(strict_types=1);

use App\Modules\Codebook\Http\CodebookController;
use Larapix\Core\Http\Router;

return static function (Router $router): void {
    $router->prefix('api/v1/codebook')
        ->middleware(['auth'])
        ->name('api.v1.codebook.')
        ->group(static function (Router $router): void {
            $router->middleware(['permission:codebook.read'])
                ->group(static function (Router $router): void {
                    $router->get('/sets', [CodebookController::class, 'indexSets'])->name('sets.index');
                    $router->get('/sets/{code}', [CodebookController::class, 'showSet'])->name('sets.show');
                    $router->get('/sets/{code}/items', [CodebookController::class, 'indexItems'])->name('items.index');
                    $router->get('/sets/{code}/items/{itemCode}', [CodebookController::class, 'showItem'])->name('items.show');
                });

            $router->middleware(['permission:codebook.manage'])
                ->group(static function (Router $router): void {
                    $router->post('/sets', [CodebookController::class, 'storeSet'])->name('sets.store');
                    $router->put('/sets/{code}', [CodebookController::class, 'updateSet'])->name('sets.update');
                    $router->delete('/sets/{code}', [CodebookController::class, 'destroySet'])->name('sets.destroy');
                    $router->post('/sets/{code}/items', [CodebookController::class, 'storeItem'])->name('items.store');
                    $router->put('/sets/{code}/items/{itemCode}', [CodebookController::class, 'updateItem'])->name('items.update');
                    $router->delete('/sets/{code}/items/{itemCode}', [CodebookController::class, 'destroyItem'])->name('items.destroy');
                });
        });
};
