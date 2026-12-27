<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Illuminate\Contracts\Events\Dispatcher as IlluminateEventDispatcherContract;
use Larapix\Core\Application\Application;
use Larapix\Core\Application\ConfigLoader;
use Larapix\Core\Application\RuntimeConfigValidator;
use Larapix\Core\Http\Router;
use LogicException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class OptimizeCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct('optimize');
    }

    protected function configure(): void
    {
        $this->setDescription('Compile fresh configuration, module manifest, and route caches for production');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Always read uncached source config & modules so re-running optimize never re-exports stale caches
        $freshConfig = (new ConfigLoader())->load($this->app->configPath(), cacheFile: null);
        (new RuntimeConfigValidator())->validate($freshConfig);

        $freshModules = $this->app->discoverFreshModules($freshConfig);

        $cacheDir = $this->app->cachePath();

        if (! is_dir($cacheDir)) {
            mkdir($cacheDir, 0775, true);
        }

        $configCache = $this->app->cachePath('config.php');
        $modulesCache = $this->app->moduleCachePath($freshConfig);
        $routesCache = $this->app->cachePath('routes.php');

        $compiledRoutes = null;
        $routeSkipReason = null;

        try {
            $freshRouter = new Router(
                $this->app->container()->make(IlluminateEventDispatcherContract::class),
                $this->app->containerAdapter(),
            );
            $this->app->loadRoutes($freshRouter, useCache: false, modules: $freshModules);
            $compiledRoutes = $freshRouter->compileRoutes();
        } catch (LogicException $exception) {
            $routeSkipReason = $exception->getMessage();
        }

        // Publish atomically after all fresh inputs have validated cleanly
        $this->writePhpCache($configCache, $freshConfig->all());
        $freshModules->discovery()->compileCache($modulesCache, $freshModules->all());

        $output->writeln('<info>Configuration cached:</info> ' . $configCache);
        $output->writeln('<info>Module manifest cached:</info> ' . $modulesCache);

        if ($compiledRoutes !== null) {
            $this->writePhpCache($routesCache, $compiledRoutes);
            $output->writeln('<info>Routes cached:</info> ' . $routesCache);
        } else {
            if (is_file($routesCache)) {
                unlink($routesCache);
            }

            $output->writeln('<comment>Skipped route cache: ' . $routeSkipReason . '</comment>');
        }

        return Command::SUCCESS;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function writePhpCache(string $targetPath, array $payload): void
    {
        $directory = dirname($targetPath);

        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $content = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($payload, true) . ";\n";
        $temp = $targetPath . '.tmp.' . bin2hex(random_bytes(4));
        file_put_contents($temp, $content, LOCK_EX);
        rename($temp, $targetPath);
    }
}
