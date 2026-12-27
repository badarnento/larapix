<?php

declare(strict_types=1);

namespace Larapi\Core\Console;

use Closure;
use Larapi\Core\Application\Application;
use Larapi\Core\Console\Commands\CacheClearCommand;
use Larapi\Core\Console\Commands\DbSeedCommand;
use Larapi\Core\Console\Commands\ExtensionListCommand;
use Larapi\Core\Console\Commands\JwtSecretCommand;
use Larapi\Core\Console\Commands\KeyGenerateCommand;
use Larapi\Core\Console\Commands\MakeControllerCommand;
use Larapi\Core\Console\Commands\MakeMigrationCommand;
use Larapi\Core\Console\Commands\MakeModuleCommand;
use Larapi\Core\Console\Commands\MakeRepositoryCommand;
use Larapi\Core\Console\Commands\MakeRequestCommand;
use Larapi\Core\Console\Commands\MakeServiceCommand;
use Larapi\Core\Console\Commands\MigrateCommand;
use Larapi\Core\Console\Commands\MigrateRollbackCommand;
use Larapi\Core\Console\Commands\MigrateStatusCommand;
use Larapi\Core\Console\Commands\ModuleListCommand;
use Larapi\Core\Console\Commands\OptimizeCommand;
use Larapi\Core\Console\Commands\RouteListCommand;
use Larapi\Core\Console\Commands\ServeCommand;
use Larapi\Core\Console\Commands\TestCommand;
use Symfony\Component\Console\Application as SymfonyConsoleApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ConsoleKernel
{
    private readonly SymfonyConsoleApplication $console;

    public function __construct(
        private readonly Application $app,
    ) {
        $this->console = new SymfonyConsoleApplication(
            $this->app->config()->string('app.name', 'Larapi'),
            '1.0.0',
        );
        $this->console->setAutoExit(false);

        $this->registerBuiltInCommands();
        $this->loadConsoleRoutes();
    }

    public function addCommand(Command $command): self
    {
        $this->console->add($command);

        return $this;
    }

    public function handle(?InputInterface $input = null, ?OutputInterface $output = null): int
    {
        return $this->console->run($input, $output);
    }

    public function symfony(): SymfonyConsoleApplication
    {
        return $this->console;
    }

    private function registerBuiltInCommands(): void
    {
        $this->console->addCommands([
            new ServeCommand($this->app),
            new KeyGenerateCommand($this->app),
            new JwtSecretCommand($this->app),
            new RouteListCommand($this->app),
            new ModuleListCommand($this->app->modules()),
            new ExtensionListCommand($this->app->extensions()),
            new MakeModuleCommand($this->app),
            new MakeControllerCommand($this->app),
            new MakeServiceCommand($this->app),
            new MakeRequestCommand($this->app),
            new MakeRepositoryCommand($this->app),
            new MakeMigrationCommand($this->app),
            new MigrateCommand($this->app->container()),
            new MigrateRollbackCommand($this->app->container()),
            new MigrateStatusCommand($this->app->container()),
            new DbSeedCommand($this->app->container()),
            new OptimizeCommand($this->app),
            new CacheClearCommand($this->app),
            new TestCommand($this->app),
        ]);
    }

    private function loadConsoleRoutes(): void
    {
        $consoleFile = $this->app->basePath('routes/console.php');

        if (! is_file($consoleFile) || ! is_readable($consoleFile)) {
            return;
        }

        $registrar = require $consoleFile;

        if ($registrar instanceof Closure) {
            $registrar($this, $this->app);
        }
    }
}
