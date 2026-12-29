<?php

declare(strict_types=1);

use App\Modules\AuditTrails\Commands\AuditFailedOutboxCommand;
use App\Modules\AuditTrails\Commands\AuditProcessOutboxCommand;
use App\Modules\AuditTrails\Commands\AuditPruneCommand;
use App\Modules\AuditTrails\Commands\AuditRetryOutboxCommand;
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
    if ($app->modules()->isEnabled('auth')) {
        $console->addCommand(new CreateAdminCommand($app->container()));
        $console->addCommand(new PruneRefreshTokensCommand($app->container()));
    }

    if ($app->modules()->isEnabled('audit_trails')) {
        $console->addCommand(new AuditProcessOutboxCommand($app->container()));
        $console->addCommand(new AuditFailedOutboxCommand($app->container()));
        $console->addCommand(new AuditRetryOutboxCommand($app->container()));
        $console->addCommand(new AuditPruneCommand($app->container()));
    }
};
