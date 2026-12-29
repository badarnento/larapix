<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails\Commands;

use App\Modules\AuditTrails\AuditTrailRepository;
use Larapix\Core\Contracts\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class AuditRetryOutboxCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('audit:retry');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Re-queue failed audit outbox events for asynchronous retry')
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'Specific failed outbox row ID to retry')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Retry all failed audit outbox events')
            ->addOption('connection', null, InputOption::VALUE_REQUIRED, 'Database connection name (defaults to AUDIT_DB_CONNECTION or default DB)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawId = $input->getOption('id');
        $all = (bool) $input->getOption('all');
        $rawConnection = $input->getOption('connection');
        $connectionName = is_string($rawConnection) && trim($rawConnection) !== '' ? trim($rawConnection) : null;

        if (! $all && ($rawId === null || $rawId === '')) {
            $output->writeln('<error>Specify --id=<ID> or --all to retry failed audit outbox events.</error>');

            return Command::INVALID;
        }

        $id = null;

        if (! $all) {
            if (! is_string($rawId) || ! ctype_digit($rawId)) {
                $output->writeln('<error>Option --id must be a positive integer.</error>');

                return Command::INVALID;
            }

            $id = (int) $rawId;
        }

        $count = $this->container->make(AuditTrailRepository::class)->retryFailedOutbox($id, $connectionName);
        $output->writeln(sprintf('<info>Re-queued %d failed audit outbox event(s).</info>', $count));

        return Command::SUCCESS;
    }
}
