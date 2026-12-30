<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue\Commands;

use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Extensions\Queue\PersistentQueueDriverInterface;
use Larapix\Extensions\Queue\QueueDispatcherInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class QueueFailedCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('queue:failed');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('List failed (dead-letter) queue jobs')
            ->addOption('queue', null, InputOption::VALUE_REQUIRED, 'Optional queue name filter')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum failed jobs to display', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dispatcher = $this->container->make(QueueDispatcherInterface::class);

        if (! $dispatcher instanceof PersistentQueueDriverInterface) {
            $output->writeln('<comment>Current queue driver does not maintain a persistent dead-letter store.</comment>');

            return Command::SUCCESS;
        }

        $rawQueue = $input->getOption('queue');
        $queue = is_string($rawQueue) && trim($rawQueue) !== '' ? trim($rawQueue) : null;
        $rawLimit = trim((string) $input->getOption('limit'));

        if (! ctype_digit($rawLimit) || (int) $rawLimit < 1) {
            $output->writeln('<error>Option --limit must be a positive integer.</error>');

            return Command::INVALID;
        }

        $rows = $dispatcher->listFailed($queue, (int) $rawLimit);

        if ($rows === []) {
            $output->writeln('<info>No failed queue jobs found.</info>');

            return Command::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['ID', 'Queue', 'Job', 'Failed At', 'Error']);

        foreach ($rows as $row) {
            $table->addRow([
                $row['id'],
                $row['queue'],
                $row['job_class'],
                $row['failed_at'],
                mb_substr($row['error'], 0, 80),
            ]);
        }

        $table->render();

        return Command::SUCCESS;
    }
}
