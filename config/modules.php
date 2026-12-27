<?php

declare(strict_types=1);

use Larapix\Core\Application\Env;

return [
    /*
     * When false, only modules explicitly listed in bootstrap/modules.php
     * (or compiled into the cache file) are loaded, avoiding directory scans.
     * Set MODULES_AUTO_DISCOVER=true in local dev if you prefer auto-discovery.
     */
    'auto_discover' => Env::bool('MODULES_AUTO_DISCOVER', false),

    'paths' => [
        'app/Modules',
    ],

    /*
     * Enable to discover external Composer module packages declaring
     * "extra.larapix.modules" in their composer.json.
     */
    'discover_composer_packages' => Env::bool('MODULES_DISCOVER_COMPOSER', false),

    'cache_path' => Env::nullableString('MODULES_CACHE_PATH'),
];
