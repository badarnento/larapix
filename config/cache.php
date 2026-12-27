<?php

declare(strict_types=1);

use Larapi\Core\Application\Env;

return [
    'default' => Env::string('CACHE_STORE', 'file'),

    'prefix' => Env::string('CACHE_PREFIX', 'larapi_cache'),

    'stores' => [
        'array' => [
            'driver' => 'array',
        ],

        'file' => [
            'driver' => 'file',
            'path' => 'storage/cache',
        ],
    ],
];
