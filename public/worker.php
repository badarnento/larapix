<?php

declare(strict_types=1);

use Larapix\Core\Runtime\HttpRuntimeInterface;

/*
|--------------------------------------------------------------------------
| Larapix FrankenPHP Worker Entry Point
|--------------------------------------------------------------------------
|
| Boots the application once per worker process and handles requests inside
| FrankenPhpWorkerRuntime with deterministic per-request state reset and
| configurable max_requests recycling.
|
*/

ignore_user_abort(true);

require dirname(__DIR__) . '/vendor/autoload.php';

/** @var Closure(?string=): HttpRuntimeInterface $runtimeFactory */
$runtimeFactory = require dirname(__DIR__) . '/bootstrap/runtime.php';

$exitCode = $runtimeFactory('frankenphp')->run();

if ($exitCode !== 0) {
    error_log('Larapix worker exited after failed request cleanup (exit ' . $exitCode . ').');
    exit($exitCode);
}
