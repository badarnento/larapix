<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Application\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class MakeRepositoryCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct('make:repository');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Generate a Repository Interface (Domain) and Eloquent Repository (Infrastructure)')
            ->addArgument('name', InputArgument::REQUIRED, 'Entity/Repository base name (e.g. Order -> OrderRepositoryInterface + EloquentOrderRepository)')
            ->addOption('module', 'm', InputOption::VALUE_REQUIRED, 'Target module name under app/Modules/ (defaults to the entity name)')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite existing files');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawName = $input->getArgument('name');

        if (! is_string($rawName) || preg_match('/^[A-Z][a-zA-Z0-9]*$/', $rawName) !== 1) {
            $output->writeln('<error>Name must be StudlyCase (e.g. Order).</error>');

            return Command::FAILURE;
        }

        $baseName = str_ends_with($rawName, 'Repository')
            ? substr($rawName, 0, -strlen('Repository'))
            : $rawName;

        $moduleOpt = $input->getOption('module');
        $module = is_string($moduleOpt) && $moduleOpt !== '' ? $moduleOpt : $baseName;

        if (preg_match('/^[A-Z][a-zA-Z0-9]*$/', $module) !== 1) {
            $output->writeln('<error>Module name must be StudlyCase.</error>');

            return Command::FAILURE;
        }

        $force = $input->getOption('force') === true;
        $moduleDir = $this->app->basePath('app/Modules/' . $module);
        $hasFlatPersistence = is_dir($moduleDir . '/Persistence');
        $hasLayeredPersistence = is_dir($moduleDir . '/Infrastructure/Persistence')
            || is_dir($moduleDir . '/Infrastructure')
            || is_dir($moduleDir . '/Presentation');

        if ($hasFlatPersistence) {
            $eloquentNamespace = 'App\\Modules\\' . $module . '\\Persistence';
            $eloquentPath = $moduleDir . '/Persistence/Eloquent' . $baseName . 'Repository.php';

            if (is_dir($moduleDir . '/Domain/Contracts')) {
                $interfaceNamespace = 'App\\Modules\\' . $module . '\\Domain\\Contracts';
                $interfacePath = $moduleDir . '/Domain/Contracts/' . $baseName . 'RepositoryInterface.php';
            } else {
                $interfaceNamespace = 'App\\Modules\\' . $module . '\\Persistence';
                $interfacePath = $moduleDir . '/Persistence/' . $baseName . 'RepositoryInterface.php';
            }
        } elseif ($hasLayeredPersistence) {
            $interfaceNamespace = 'App\\Modules\\' . $module . '\\Domain\\Contracts';
            $eloquentNamespace = 'App\\Modules\\' . $module . '\\Infrastructure\\Persistence\\Repositories';
            $interfacePath = $moduleDir . '/Domain/Contracts/' . $baseName . 'RepositoryInterface.php';
            $eloquentPath = $moduleDir . '/Infrastructure/Persistence/Repositories/Eloquent' . $baseName . 'Repository.php';
        } else {
            $interfaceNamespace = 'App\\Modules\\' . $module;
            $eloquentNamespace = 'App\\Modules\\' . $module;
            $interfacePath = $moduleDir . '/' . $baseName . 'RepositoryInterface.php';
            $eloquentPath = $moduleDir . '/Eloquent' . $baseName . 'Repository.php';
        }

        if (! $force && (is_file($interfacePath) || is_file($eloquentPath))) {
            $output->writeln('<error>Repository files already exist. Use --force to overwrite.</error>');

            return Command::FAILURE;
        }

        foreach ([$interfacePath, $eloquentPath] as $file) {
            $dir = dirname($file);

            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
        }

        $interfaceStub = <<<PHP
<?php

declare(strict_types=1);

namespace {$interfaceNamespace};

interface {$baseName}RepositoryInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function findById(int \$id): ?array;
}

PHP;

        $interfaceImport = $interfaceNamespace !== $eloquentNamespace
            ? "use {$interfaceNamespace}\\{$baseName}RepositoryInterface;\n"
            : '';

        $eloquentStub = <<<PHP
<?php

declare(strict_types=1);

namespace {$eloquentNamespace};

{$interfaceImport}use Larapix\Core\Database\DatabaseManager;

final class Eloquent{$baseName}Repository implements {$baseName}RepositoryInterface
{
    public function __construct(
        private readonly DatabaseManager \$database,
    ) {}

    public function findById(int \$id): ?array
    {
        \$this->database->boot();

        // Replace with your Eloquent Model or Query Builder call.
        return null;
    }
}

PHP;

        file_put_contents($interfacePath, $interfaceStub);
        file_put_contents($eloquentPath, $eloquentStub);

        $output->writeln('<info>Created interface:</info> ' . $interfacePath);
        $output->writeln('<info>Created repository:</info> ' . $eloquentPath);

        $hasProvider = is_file($moduleDir . '/' . $module . 'ServiceProvider.php')
            || is_file($moduleDir . '/Providers/' . $module . 'ServiceProvider.php');

        if ($hasProvider) {
            $output->writeln(sprintf(
                '<comment>Bind %sRepositoryInterface::class => Eloquent%sRepository::class inside %sServiceProvider.</comment>',
                $baseName,
                $baseName,
                $module,
            ));
        } else {
            $output->writeln(sprintf(
                '<comment>For simple CRUD, inject Eloquent%sRepository directly, or add a %sServiceProvider in module.php to bind %sRepositoryInterface.</comment>',
                $baseName,
                $module,
                $baseName,
            ));
        }

        return Command::SUCCESS;
    }
}
