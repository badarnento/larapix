<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue\Commands;

use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Extensions\Queue\PersistentQueueDriverInterface;
use Larapix\Extensions\Queue\QueueDispatcherInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class QueueRetryCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('queue:retry');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Re-queue failed (dead-letter) jobs for retry')
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'Specific failed job ID to retry')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Retry all failed jobs (optionally scoped by --queue)')
            ->addOption('queue', null, InputOption::VALUE_REQUIRED, 'Queue name filter (required for Redis driver; defaults to "default")', 'default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dispatcher = $this->container->make(QueueDispatcherInterface::class);

        if (! $dispatcher instanceof PersistentQueueDriverInterface) {
            $output->writeln('<comment>Current queue driver does not maintain a persistent dead-letter store.</comment>');

            return Command::SUCCESS;
        }

        $rawId = $input->getOption('id');
        $id = is_string($rawId) && trim($rawId) !== '' ? trim($rawId) : null;
        $all = (bool) $input->getOption('all');
        $rawQueue = $input->getOption('queue');
        $queue = is_string($rawQueue) && trim($rawQueue) !== '' ? trim($rawQueue) : null;

        if (($id === null && ! $all) || ($id !== null && $all)) {
            $output->writeln('<error>Specify either --id=<ID> or --all.</error>');

            return Command::INVALID;
        }

        $count = $dispatcher->retryFailed($id, $queue);
        $output->writeln(sprintf('<info>Re-queued %d failed job(s).</info>', $count));

        return Command::SUCCESS;
    }
}
