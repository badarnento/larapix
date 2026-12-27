<?php

declare(strict_types=1);

use Larapi\Core\Runtime\HttpRuntimeInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

/** @var Closure(?string=, ?string=): HttpRuntimeInterface $runtimeFactory */
$runtimeFactory = require dirname(__DIR__) . '/bootstrap/runtime.php';

// Standard non-persistent HTTP entry point (Built-in Server, FrankenPHP Classic, PHP-FPM).
$runtimeFactory(null, 'classic')->run();
