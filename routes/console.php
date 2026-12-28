<?php

declare(strict_types=1);

use App\Modules\Auth\CreateAdminCommand;
use App\Modules\Auth\RefreshTokens\PruneRefreshTokensCommand;
use Larapix\Core\Application\Application;
use Larapix\Core\Console\ConsoleKernel;

/*
|--------------------------------------------------------------------------
| Console Commands & Scheduled Tasks
|--------------------------------------------------------------------------
|
| Register module or application Symfony Console commands on $console, or
| schedule recurring tasks when the optional Scheduler extension is enabled.
|
*/

return static function (ConsoleKernel $console, Application $app): void {
    if (! $app->modules()->isEnabled('auth')) {
        return;
    }

    $console->addCommand(new CreateAdminCommand($app->container()));
    $console->addCommand(new PruneRefreshTokensCommand($app->container()));
};
