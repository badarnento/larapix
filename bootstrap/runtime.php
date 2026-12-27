<?php

declare(strict_types=1);

use Larapi\Core\Application\Application;
use Larapi\Core\Application\RuntimeMode;
use Larapi\Core\Runtime\HttpRuntimeInterface;
use Larapi\Core\Runtime\RuntimeManager;

return static function (?string $forceDriver = null, ?string $forceFrankenPhpMode = null): HttpRuntimeInterface {
    /** @var Application $app */
    $app = require __DIR__ . '/app.php';
    $app->boot(RuntimeMode::Http);

    return (new RuntimeManager())->createHttpRuntime($app, $forceDriver, $forceFrankenPhpMode);
};
