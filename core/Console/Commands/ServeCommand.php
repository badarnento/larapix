<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Application\Application;
use Larapix\Core\Runtime\RuntimeManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class ServeCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct('serve');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Start the Larapix PHP built-in development server (development only)')
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Host address to bind')
            ->addOption('port', null, InputOption::VALUE_REQUIRED, 'Port number to bind');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $hostOpt = $input->getOption('host');
        $portOpt = $input->getOption('port');

        if (is_string($hostOpt) && $hostOpt !== '') {
            $host = $hostOpt;
        } else {
            $host = $this->app->config()->string('runtime.http.host', '127.0.0.1');
        }

        $port = is_string($portOpt) && is_numeric($portOpt)
            ? (int) $portOpt
            : $this->app->config()->int('runtime.http.port', 8400);

        if ($port < 1 || $port > 65535) {
            $output->writeln(sprintf('<error>Invalid port %d. Expected 1-65535.</error>', $port));

            return Command::FAILURE;
        }

        $command = RuntimeManager::builtInServerCommand($this->app->basePath(), $host, $port);

        $output->writeln(sprintf('<info>Larapix development server running at http://%s:%d</info>', $host, $port));
        $output->writeln('<comment>Press Ctrl+C to stop. Do not use the built-in server in production.</comment>');

        $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $this->app->basePath());

        if (! is_resource($process)) {
            $output->writeln('<error>Failed to start PHP built-in server process.</error>');

            return Command::FAILURE;
        }

        $exitCode = proc_close($process);

        return $exitCode === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
