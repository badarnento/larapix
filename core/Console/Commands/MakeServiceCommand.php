<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Application\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class MakeServiceCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct('make:service');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Generate an application service class')
            ->addArgument('name', InputArgument::REQUIRED, 'Service class name (e.g. OrderService)')
            ->addOption('module', 'm', InputOption::VALUE_REQUIRED, 'Target module name under app/Modules/')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite if file already exists');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = $input->getArgument('name');
        $module = $input->getOption('module');

        if (! is_string($name) || preg_match('/^[A-Z][a-zA-Z0-9]*$/', $name) !== 1) {
            $output->writeln('<error>Service name must be StudlyCase (e.g. OrderService).</error>');

            return Command::FAILURE;
        }

        if (is_string($module) && $module !== '') {
            if (preg_match('/^[A-Z][a-zA-Z0-9]*$/', $module) !== 1) {
                $output->writeln('<error>Module name must be StudlyCase.</error>');

                return Command::FAILURE;
            }

            $isLayered = is_dir($this->app->basePath('app/Modules/' . $module . '/Application'))
                || is_dir($this->app->basePath('app/Modules/' . $module . '/Presentation'));

            if ($isLayered) {
                $namespace = 'App\\Modules\\' . $module . '\\Application\\Services';
                $path = $this->app->basePath('app/Modules/' . $module . '/Application/Services/' . $name . '.php');
            } else {
                $namespace = 'App\\Modules\\' . $module;
                $path = $this->app->basePath('app/Modules/' . $module . '/' . $name . '.php');
            }
        } else {
            $namespace = 'App\\Services';
            $path = $this->app->basePath('app/Services/' . $name . '.php');
        }

        if (is_file($path) && $input->getOption('force') !== true) {
            $output->writeln(sprintf('<error>File "%s" already exists. Use --force to overwrite.</error>', $path));

            return Command::FAILURE;
        }

        $dir = dirname($path);

        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $stub = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

final class {$name}
{
    public function execute(): void {}
}

PHP;

        file_put_contents($path, $stub);
        $output->writeln('<info>Created service:</info> ' . $path);

        return Command::SUCCESS;
    }
}
