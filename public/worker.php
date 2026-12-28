<?php

declare(strict_types=1);

use Larapix\Core\Runtime\FrankenPhpWorkerRuntime;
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

$runtime = $runtimeFactory('frankenphp');
$exitCode = $runtime->run();

if ($exitCode !== 0) {
    $detail = '';

    if ($runtime instanceof FrankenPhpWorkerRuntime && $runtime->lastCleanupError() !== null) {
        $error = $runtime->lastCleanupError();
        $detail = sprintf(' [%s: %s]', $error::class, $error->getMessage());
    }

    error_log('Larapix worker exited after failed request cleanup (exit ' . $exitCode . ')' . $detail . '.');
    exit($exitCode);
}
