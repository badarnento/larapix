<?php

declare(strict_types=1);

use Larapix\Core\Runtime\HttpRuntimeInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

/** @var Closure(?string=): HttpRuntimeInterface $runtimeFactory */
$runtimeFactory = require dirname(__DIR__) . '/bootstrap/runtime.php';

// Standard per-request HTTP entry point (PHP Built-in Server and PHP-FPM + Nginx).
$runtimeFactory(PHP_SAPI === 'cli-server' ? 'builtin' : 'fpm')->run();
