<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\MigrationRunnerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class MigrateStatusCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('migrate:status');
    }

    protected function configure(): void
    {
        $this->setDescription('Show the status of each database migration');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $runner = $this->container->make(MigrationRunnerInterface::class);
        $statuses = $runner->status();

        if ($statuses === []) {
            $output->writeln('<comment>No migration files found.</comment>');

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($statuses as $row) {
            $rows[] = [
                $row['migration'],
                $row['ran'] ? 'Ran' : 'Pending',
                $row['batch'] !== null ? (string) $row['batch'] : '-',
            ];
        }

        $table = new Table($output);
        $table
            ->setHeaders(['Migration', 'Status', 'Batch'])
            ->setRows($rows);
        $table->render();

        return Command::SUCCESS;
    }
}
