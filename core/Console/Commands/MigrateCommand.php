<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\MigrationRunnerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class MigrateCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('migrate');
    }

    protected function configure(): void
    {
        $this->setDescription('Run pending database migrations');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $runner = $this->container->make(MigrationRunnerInterface::class);
        $migrated = $runner->migrate();

        if ($migrated === []) {
            $output->writeln('<info>Nothing to migrate.</info>');

            return Command::SUCCESS;
        }

        foreach ($migrated as $migration) {
            $output->writeln(sprintf('<info>Migrated:</info> %s', $migration));
        }

        return Command::SUCCESS;
    }
}
