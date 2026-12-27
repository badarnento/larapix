<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Application\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class MakeControllerCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct('make:controller');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Generate an API HTTP controller class')
            ->addArgument('name', InputArgument::REQUIRED, 'Controller class name (e.g. OrderController)')
            ->addOption('module', 'm', InputOption::VALUE_REQUIRED, 'Target module name under app/Modules/ (e.g. Order)')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite if file already exists');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = $input->getArgument('name');
        $module = $input->getOption('module');

        if (! is_string($name) || preg_match('/^[A-Z][a-zA-Z0-9]*$/', $name) !== 1) {
            $output->writeln('<error>Controller name must be StudlyCase (e.g. OrderController).</error>');

            return Command::FAILURE;
        }

        if (is_string($module) && $module !== '') {
            if (preg_match('/^[A-Z][a-zA-Z0-9]*$/', $module) !== 1) {
                $output->writeln('<error>Module name must be StudlyCase.</error>');

                return Command::FAILURE;
            }

            $moduleDir = $this->app->basePath('app/Modules/' . $module);
            $useFlatHttp = is_dir($moduleDir . '/Http') || ! is_dir($moduleDir . '/Presentation');

            if ($useFlatHttp) {
                $namespace = 'App\\Modules\\' . $module . '\\Http';
                $path = $moduleDir . '/Http/' . $name . '.php';
            } else {
                $namespace = 'App\\Modules\\' . $module . '\\Presentation\\Http\\Controllers';
                $path = $moduleDir . '/Presentation/Http/Controllers/' . $name . '.php';
            }
        } else {
            $namespace = 'App\\Http\\Controllers';
            $path = $this->app->basePath('app/Http/Controllers/' . $name . '.php');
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

use Illuminate\Http\JsonResponse;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\RequestContext;

final class {$name}
{
    public function __construct(
        private readonly RequestContext \$context,
    ) {}

    public function index(): JsonResponse
    {
        return ApiResponse::success(
            data: [],
            message: 'OK',
            requestId: \$this->context->requestId(),
        );
    }
}

PHP;

        file_put_contents($path, $stub);
        $output->writeln('<info>Created controller:</info> ' . $path);

        return Command::SUCCESS;
    }
}
