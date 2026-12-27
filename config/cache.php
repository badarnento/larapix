<?php

declare(strict_types=1);

use Larapix\Core\Application\Env;

return [
    'default' => Env::string('CACHE_STORE', 'file'),

    'prefix' => Env::string('CACHE_PREFIX', 'larapix_cache'),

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
