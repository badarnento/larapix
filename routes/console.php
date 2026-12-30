<?php

declare(strict_types=1);

use App\Modules\AuditTrails\Commands\AuditFailedOutboxCommand;
use App\Modules\AuditTrails\Commands\AuditProcessOutboxCommand;
use App\Modules\AuditTrails\Commands\AuditPruneCommand;
use App\Modules\AuditTrails\Commands\AuditRetryOutboxCommand;
use App\Modules\Auth\CreateAdminCommand;
use App\Modules\Auth\RefreshTokens\PruneRefreshTokensCommand;
use App\Modules\Codebook\Commands\CodebookCacheClearCommand;
use App\Modules\SystemSettings\Commands\SettingsCacheClearCommand;
use App\Modules\SystemSettings\Commands\SettingsGetCommand;
use App\Modules\SystemSettings\Commands\SettingsSetCommand;
use Larapix\Core\Application\Application;
use Larapix\Core\Console\ConsoleKernel;
use Larapix\Extensions\Queue\Commands\QueueFailedCommand;
use Larapix\Extensions\Queue\Commands\QueueRetryCommand;
use Larapix\Extensions\Queue\Commands\QueueWorkCommand;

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

    if ($app->modules()->isEnabled('codebook')) {
        $console->addCommand(new CodebookCacheClearCommand($app->container()));
    }

    if ($app->modules()->isEnabled('system_settings')) {
        $console->addCommand(new SettingsGetCommand($app->container()));
        $console->addCommand(new SettingsSetCommand($app->container()));
        $console->addCommand(new SettingsCacheClearCommand($app->container()));
    }

    if ($app->isFeatureEnabled('queue')) {
        $console->addCommand(new QueueWorkCommand($app->container()));
        $console->addCommand(new QueueFailedCommand($app->container()));
        $console->addCommand(new QueueRetryCommand($app->container()));
    }
};
