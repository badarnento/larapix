<?php

declare(strict_types=1);

arch('all core, extensions, and app files declare strict types')
    ->expect(['Larapix\Core', 'Larapix\Extensions', 'App'])
    ->toUseStrictTypes();

arch('core contracts namespace contains only interfaces')
    ->expect('Larapix\Core\Contracts')
    ->toBeInterfaces();

arch('core does not depend on modules, extensions, or Laravel Foundation')
    ->expect('Larapix\Core')
    ->not->toUse([
        'Larapix\Extensions',
        'App',
        'Illuminate\Foundation',
        'Illuminate\Support\Facades',
    ]);

arch('application modules never use Laravel Foundation or static facades')
    ->expect('App')
    ->not->toUse([
        'Illuminate\Foundation',
        'Illuminate\Support\Facades',
    ]);

$moduleHttpLayers = ['App\Modules\*\Http'];

if ((glob(dirname(__DIR__, 2) . '/app/Modules/*/Presentation', GLOB_ONLYDIR) ?: []) !== []) {
    $moduleHttpLayers[] = 'App\Modules\*\Presentation';
}

arch('module HTTP layers never depend directly on Eloquent models or query builders')
    ->expect($moduleHttpLayers)
    ->not->toUse([
        'Illuminate\Database\Eloquent\Model',
        'Illuminate\Database\Eloquent\Builder',
        'Illuminate\Database\Query\Builder',
    ]);

arch('auth module never couples to User module persistence implementations')
    ->expect('App\Modules\Auth')
    ->not->toUse([
        'App\Modules\User\UserModel',
        'App\Modules\User\EloquentUserRepository',
    ]);

arch('extensions never depend on application modules or Laravel Foundation')
    ->expect('Larapix\Extensions')
    ->not->toUse([
        'App\Modules',
        'App\Shared',
        'Illuminate\Foundation',
        'Illuminate\Support\Facades',
    ]);

arch('application modules never depend on concrete extension drivers')
    ->expect('App\Modules')
    ->not->toUse([
        'Larapix\Extensions\Filesystem\LocalStorageDriver',
        'Larapix\Extensions\Queue\DatabaseQueueDriver',
        'Larapix\Extensions\Queue\InMemoryQueueDriver',
        'Larapix\Extensions\Queue\RedisQueueDriver',
        'Larapix\Extensions\Queue\SyncQueueDriver',
        'Larapix\Extensions\Redis\PhpRedisClient',
    ]);

arch('runtime drivers remain isolated from business modules and extensions')
    ->expect('Larapix\Core\Runtime')
    ->not->toUse([
        'App\Modules',
        'App\Shared',
        'Larapix\Extensions',
    ]);
