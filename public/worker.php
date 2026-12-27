<?php

declare(strict_types=1);

use Larapi\Core\Runtime\HttpRuntimeInterface;

/*
|--------------------------------------------------------------------------
| Larapi FrankenPHP Worker Mode Entry Point
|--------------------------------------------------------------------------
|
| Boots the application once per worker process and handles requests inside
| FrankenPhpWorkerRuntime with deterministic per-request state reset and
| configurable max_requests recycling.
|
*/

ignore_user_abort(true);

require dirname(__DIR__) . '/vendor/autoload.php';

/** @var Closure(?string=, ?string=): HttpRuntimeInterface $runtimeFactory */
$runtimeFactory = require dirname(__DIR__) . '/bootstrap/runtime.php';

$exitCode = $runtimeFactory('frankenphp', 'worker')->run();

if ($exitCode !== 0) {
    exit($exitCode);
}
