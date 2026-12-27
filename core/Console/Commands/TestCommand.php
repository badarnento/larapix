<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Application\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class TestCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct('test');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Run the Pest automated test suite')
            ->addOption('filter', null, InputOption::VALUE_REQUIRED, 'Filter which tests to run')
            ->addOption('testsuite', null, InputOption::VALUE_REQUIRED, 'Run a specific test suite (Unit, Integration, Feature, Architecture, Runtime)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $pestBinary = $this->app->basePath('vendor/bin/pest');

        if (! is_file($pestBinary)) {
            $output->writeln('<error>Pest binary not found at vendor/bin/pest. Run "composer install".</error>');

            return Command::FAILURE;
        }

        $command = [PHP_BINARY, $pestBinary];
        $filter = $input->getOption('filter');
        $suite = $input->getOption('testsuite');

        if (is_string($filter) && $filter !== '') {
            $command[] = '--filter=' . $filter;
        }

        if (is_string($suite) && $suite !== '') {
            $command[] = '--testsuite=' . $suite;
        }

        $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $this->app->basePath());

        if (! is_resource($process)) {
            $output->writeln('<error>Unable to launch Pest test runner.</error>');

            return Command::FAILURE;
        }

        return proc_close($process) === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
