<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Larapix PHP Built-in Development Server Router
|--------------------------------------------------------------------------
|
| Development-only router script for `php artisan serve`.
| Serves real static files located strictly inside `public/` and routes
| all other requests through `public/index.php`.
|
*/

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url(is_string($requestUri) ? $requestUri : '/', PHP_URL_PATH);
$decodedPath = is_string($path) ? rawurldecode($path) : '/';

$publicRoot = realpath(dirname(__DIR__, 2) . '/public');

if ($publicRoot !== false && $decodedPath !== '/' && ! str_contains($decodedPath, "\0")) {
    $candidate = realpath($publicRoot . '/' . ltrim($decodedPath, '/'));

    if (
        $candidate !== false
        && str_starts_with($candidate, $publicRoot . DIRECTORY_SEPARATOR)
        && is_file($candidate)
        && ! str_ends_with(strtolower($candidate), '.php')
    ) {
        return false;
    }
}

require dirname(__DIR__, 2) . '/public/index.php';

return true;
