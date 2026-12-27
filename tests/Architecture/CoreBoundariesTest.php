<?php

declare(strict_types=1);

arch('all core, extensions, and app files declare strict types')
    ->expect(['Larapi\Core', 'Larapi\Extensions', 'App'])
    ->toUseStrictTypes();

arch('core contracts namespace contains only interfaces')
    ->expect('Larapi\Core\Contracts')
    ->toBeInterfaces();

arch('core does not depend on modules, extensions, or Laravel Foundation')
    ->expect('Larapi\Core')
    ->not->toUse([
        'Larapi\Extensions',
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

arch('module HTTP layers never depend directly on Eloquent models or query builders')
    ->expect(['App\Modules\*\Http', 'App\Modules\*\Presentation'])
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
    ->expect('Larapi\Extensions')
    ->not->toUse([
        'App\Modules',
        'App\Shared',
        'Illuminate\Foundation',
        'Illuminate\Support\Facades',
    ]);

arch('application modules never depend on concrete extension drivers')
    ->expect('App\Modules')
    ->not->toUse([
        'Larapi\Extensions\Filesystem\LocalStorageDriver',
        'Larapi\Extensions\Queue\InMemoryQueueDriver',
        'Larapi\Extensions\Queue\SyncQueueDriver',
        'Larapi\Extensions\Redis\PhpRedisClient',
    ]);

arch('runtime drivers remain isolated from business modules and extensions')
    ->expect('Larapi\Core\Runtime')
    ->not->toUse([
        'App\Modules',
        'App\Shared',
        'Larapi\Extensions',
    ]);
