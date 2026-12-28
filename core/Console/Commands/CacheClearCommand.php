<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Application\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class CacheClearCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct('cache:clear');
    }

    protected function configure(): void
    {
        $this->setDescription('Clear compiled framework caches and file cache entries');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $removed = 0;

        $frameworkCaches = array_values(array_unique([
            $this->app->cachePath('config.php'),
            $this->app->moduleCachePath(),
            $this->app->cachePath('routes.php'),
        ]));

        foreach ($frameworkCaches as $path) {
            if (is_file($path)) {
                unlink($path);
                $removed++;
            }
        }

        $cacheDir = $this->app->storagePath('cache');

        if (is_dir($cacheDir)) {
            $removed += $this->purgeDirectory($cacheDir, preserveRoot: true);
        }

        $output->writeln(sprintf('<info>Cleared %d cache artifact(s).</info>', $removed));

        return Command::SUCCESS;
    }

    private function purgeDirectory(string $directory, bool $preserveRoot): int
    {
        $removed = 0;
        $entries = scandir($directory);

        if ($entries === false) {
            return 0;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            if ($preserveRoot && $entry === '.gitkeep') {
                continue;
            }

            $path = $directory . '/' . $entry;

            if (is_dir($path) && ! is_link($path)) {
                $removed += $this->purgeDirectory($path, preserveRoot: false);
                @rmdir($path);

                continue;
            }

            if ((is_file($path) || is_link($path)) && @unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }
}
