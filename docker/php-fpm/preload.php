<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Larapix Production OPcache Preload Script
|--------------------------------------------------------------------------
|
| Preloads core runtime, HTTP kernel, database, and service files into
| OPcache shared memory at PHP-FPM / FrankenPHP master process startup.
|
*/

if (! function_exists('opcache_compile_file')) {
    return;
}

$basePath = dirname(__DIR__, 2);
$autoload = $basePath . '/vendor/autoload.php';

if (is_file($autoload)) {
    require_once $autoload;
}

$directories = [
    $basePath . '/core/Contracts',
    $basePath . '/core/Application',
    $basePath . '/core/Http',
    $basePath . '/core/Http/Middleware',
    $basePath . '/core/Module',
    $basePath . '/core/Extension',
    $basePath . '/core/Runtime',
    $basePath . '/core/Database',
    $basePath . '/core/Services',
];

foreach ($directories as $directory) {
    if (! is_dir($directory)) {
        continue;
    }

    foreach (glob($directory . '/*.php') ?: [] as $file) {
        if (str_ends_with($file, '/router.php')) {
            continue;
        }

        @opcache_compile_file($file);
    }
}
