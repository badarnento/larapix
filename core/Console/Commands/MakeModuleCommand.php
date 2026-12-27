<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Application\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class MakeModuleCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct('make:module');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Scaffold a new API module under app/Modules/ (3 files by default, or --layered for full hexagonal tree)')
            ->addArgument('name', InputArgument::REQUIRED, 'StudlyCase module name (e.g. Order)')
            ->addOption('layered', 'l', InputOption::VALUE_NONE, 'Generate the full layered hexagonal module scaffold')
            ->addOption('register', 'r', InputOption::VALUE_NONE, 'Automatically register the module in bootstrap/modules.php')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite existing module files');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawName = $input->getArgument('name');

        if (! is_string($rawName) || preg_match('/^[A-Z][a-zA-Z0-9]*$/', $rawName) !== 1) {
            $output->writeln('<error>Module name must be StudlyCase starting with an uppercase letter (e.g. Product).</error>');

            return Command::FAILURE;
        }

        $slug = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $rawName));
        $moduleDir = $this->app->basePath('app/Modules/' . $rawName);
        $force = $input->getOption('force') === true;
        $layered = $input->getOption('layered') === true;

        if (is_dir($moduleDir) && ! $force) {
            $output->writeln(sprintf('<error>Module directory "%s" already exists. Use --force to overwrite.</error>', $moduleDir));

            return Command::FAILURE;
        }

        $files = $layered
            ? $this->layeredFiles($moduleDir, $rawName, $slug)
            : $this->minimalFiles($moduleDir, $rawName, $slug);

        foreach ($files as $path => $content) {
            $dir = dirname($path);

            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }

            file_put_contents($path, $content);
            $output->writeln('<info>Created:</info> ' . $path);
        }

        if ($input->getOption('register') === true) {
            $this->registerInBootstrap($rawName, $output);
        } else {
            $output->writeln(sprintf(
                '<comment>Register "%s" in bootstrap/modules.php (or re-run with --register).</comment>',
                'app/Modules/' . $rawName . '/module.php',
            ));
        }

        return Command::SUCCESS;
    }

    /**
     * @return array<string, string>
     */
    private function minimalFiles(string $moduleDir, string $name, string $slug): array
    {
        return [
            $moduleDir . '/Http/' . $name . 'Controller.php' => $this->minimalControllerStub($name, $slug),
            $moduleDir . '/routes.php' => $this->minimalRoutesStub($name, $slug),
            $moduleDir . '/module.php' => $this->minimalManifestStub($slug),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function layeredFiles(string $moduleDir, string $name, string $slug): array
    {
        return [
            $moduleDir . '/Domain/Entities/' . $name . 'Entity.php' => $this->entityStub($name),
            $moduleDir . '/Application/Queries/Get' . $name . 'StatusQuery.php' => $this->queryStub($name, $slug),
            $moduleDir . '/Presentation/Http/Controllers/' . $name . 'Controller.php' => $this->layeredControllerStub($name),
            $moduleDir . '/Providers/' . $name . 'ServiceProvider.php' => $this->providerStub($name),
            $moduleDir . '/routes.php' => $this->layeredRoutesStub($name, $slug),
            $moduleDir . '/module.php' => $this->layeredManifestStub($name, $slug),
        ];
    }

    private function registerInBootstrap(string $name, OutputInterface $output): void
    {
        $bootstrapFile = $this->app->basePath('bootstrap/modules.php');
        $entryLine = "    \$basePath . '/app/Modules/{$name}/module.php',";

        if (! is_file($bootstrapFile)) {
            $output->writeln('<comment>bootstrap/modules.php not found; skipping auto-registration.</comment>');

            return;
        }

        $contents = file_get_contents($bootstrapFile);

        if ($contents === false || str_contains($contents, "/app/Modules/{$name}/module.php")) {
            $output->writeln('<info>Module already registered in bootstrap/modules.php.</info>');

            return;
        }

        $updated = preg_replace('/\];\s*$/', $entryLine . "\n];\n", $contents, 1);

        if (is_string($updated)) {
            file_put_contents($bootstrapFile, $updated, LOCK_EX);
            $output->writeln('<info>Registered in bootstrap/modules.php:</info> app/Modules/' . $name . '/module.php');
        }
    }

    private function minimalControllerStub(string $name, string $slug): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace App\Modules\\{$name}\Http;

use Illuminate\Http\JsonResponse;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\RequestContext;

final class {$name}Controller
{
    public function __construct(
        private readonly RequestContext \$context,
    ) {}

    public function index(): JsonResponse
    {
        return ApiResponse::success(
            data: [
                'module' => '{$slug}',
                'status' => 'ready',
            ],
            message: '{$name} module ready',
            requestId: \$this->context->requestId(),
        );
    }
}

PHP;
    }

    private function minimalRoutesStub(string $name, string $slug): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

use App\Modules\\{$name}\Http\\{$name}Controller;
use Larapix\Core\Http\Router;

return static function (Router \$router): void {
    \$router->prefix('api/v1/{$slug}')->name('api.v1.{$slug}.')->group(static function (Router \$router): void {
        \$router->get('/', [{$name}Controller::class, 'index'])->name('index');
    });
};

PHP;
    }

    private function minimalManifestStub(string $slug): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

return [
    'name' => '{$slug}',
    'routes' => __DIR__ . '/routes.php',
];

PHP;
    }

    private function entityStub(string $name): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace App\Modules\\{$name}\Domain\Entities;

final readonly class {$name}Entity
{
    public function __construct(
        public int|string \$id,
    ) {}
}

PHP;
    }

    private function queryStub(string $name, string $slug): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace App\Modules\\{$name}\Application\Queries;

final class Get{$name}StatusQuery
{
    /**
     * @return array{module: string, status: string}
     */
    public function execute(): array
    {
        return [
            'module' => '{$slug}',
            'status' => 'ready',
        ];
    }
}

PHP;
    }

    private function layeredControllerStub(string $name): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace App\Modules\\{$name}\Presentation\Http\Controllers;

use App\Modules\\{$name}\Application\Queries\Get{$name}StatusQuery;
use Illuminate\Http\JsonResponse;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\RequestContext;

final class {$name}Controller
{
    public function __construct(
        private readonly Get{$name}StatusQuery \$query,
        private readonly RequestContext \$context,
    ) {}

    public function index(): JsonResponse
    {
        return ApiResponse::success(
            data: \$this->query->execute(),
            message: '{$name} module ready',
            requestId: \$this->context->requestId(),
        );
    }
}

PHP;
    }

    private function providerStub(string $name): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace App\Modules\\{$name}\Providers;

use App\Modules\\{$name}\Application\Queries\Get{$name}StatusQuery;
use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\ContainerInterface;

final class {$name}ServiceProvider extends ServiceProvider
{
    public function register(ContainerInterface \$container): void
    {
        \$container->singleton(
            Get{$name}StatusQuery::class,
            static fn(): Get{$name}StatusQuery => new Get{$name}StatusQuery(),
        );
    }
}

PHP;
    }

    private function layeredRoutesStub(string $name, string $slug): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

use App\Modules\\{$name}\Presentation\Http\Controllers\\{$name}Controller;
use Larapix\Core\Http\Router;

return static function (Router \$router): void {
    \$router->prefix('api/v1/{$slug}')->name('api.v1.{$slug}.')->group(static function (Router \$router): void {
        \$router->get('/', [{$name}Controller::class, 'index'])->name('index');
    });
};

PHP;
    }

    private function layeredManifestStub(string $name, string $slug): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

use App\Modules\\{$name}\Providers\\{$name}ServiceProvider;

return [
    'name' => '{$slug}',
    'version' => '1.0.0',
    'enabled' => true,
    'dependencies' => [
        'core',
    ],
    'providers' => [
        {$name}ServiceProvider::class,
    ],
    'routes' => __DIR__ . '/routes.php',
];

PHP;
    }
}
