<?php

declare(strict_types=1);

use Larapix\Core\Application\Application;
use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Runtime\HttpRuntimeInterface;
use Larapix\Core\Runtime\RuntimeManager;

return static function (?string $forceDriver = null): HttpRuntimeInterface {
    /** @var Application $app */
    $app = require __DIR__ . '/app.php';
    $app->boot(RuntimeMode::Http);

    return (new RuntimeManager())->createHttpRuntime($app, $forceDriver);
};
