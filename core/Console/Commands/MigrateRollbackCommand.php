<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\MigrationRunnerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class MigrateRollbackCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('migrate:rollback');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Rollback the last database migration batch (or N individual migrations with --step)')
            ->addOption('step', null, InputOption::VALUE_REQUIRED, 'Number of migrations to roll back (omit to roll back the last batch)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $stepOpt = $input->getOption('step');
        $steps = is_string($stepOpt) && is_numeric($stepOpt) ? max(0, (int) $stepOpt) : 0;

        $runner = $this->container->make(MigrationRunnerInterface::class);
        $rolledBack = $runner->rollback($steps);

        if ($rolledBack === []) {
            $output->writeln('<info>Nothing to rollback.</info>');

            return Command::SUCCESS;
        }

        foreach ($rolledBack as $migration) {
            $output->writeln(sprintf('<info>Rolled back:</info> %s', $migration));
        }

        return Command::SUCCESS;
    }
}
