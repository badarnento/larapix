<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails\Commands;

use App\Modules\AuditTrails\AuditTrailRepository;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class AuditPruneCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('audit:prune');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Prune audit_trails history and completed audit_outbox rows past configured retention')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Positive retention days for audit_trails (defaults to AUDIT_RETENTION_DAYS)')
            ->addOption('outbox-days', null, InputOption::VALUE_REQUIRED, 'Positive retention days for processed audit_outbox rows (defaults to AUDIT_OUTBOX_RETENTION_DAYS)')
            ->addOption('connection', null, InputOption::VALUE_REQUIRED, 'Database connection name (defaults to AUDIT_DB_CONNECTION or default DB)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->container->make(ConfigInterface::class);
        $rawDays = $input->getOption('days');
        $rawOutboxDays = $input->getOption('outbox-days');
        $rawConnection = $input->getOption('connection');

        if ($rawDays !== null && $rawDays !== '') {
            if (! is_string($rawDays) || ! ctype_digit($rawDays) || (int) $rawDays < 1) {
                $output->writeln('<error>Option --days must be a positive integer (>= 1).</error>');

                return Command::INVALID;
            }

            $days = (int) $rawDays;
        } else {
            $days = max(1, $config->int('audit.retention_days', 90));
        }

        if ($rawOutboxDays !== null && $rawOutboxDays !== '') {
            if (! is_string($rawOutboxDays) || ! ctype_digit($rawOutboxDays) || (int) $rawOutboxDays < 1) {
                $output->writeln('<error>Option --outbox-days must be a positive integer (>= 1).</error>');

                return Command::INVALID;
            }

            $outboxDays = (int) $rawOutboxDays;
        } else {
            $outboxDays = max(1, $config->int('audit.outbox_retention_days', 7));
        }

        $connectionName = is_string($rawConnection) && trim($rawConnection) !== '' ? trim($rawConnection) : null;
        $result = $this->container->make(AuditTrailRepository::class)->prune($days, $outboxDays, connectionName: $connectionName);

        $output->writeln(sprintf(
            '<info>Pruned %d audit trail record(s) (older than %d days) and %d processed outbox row(s) (older than %d days).</info>',
            $result['trails'],
            $days,
            $result['outbox'],
            $outboxDays,
        ));

        return Command::SUCCESS;
    }
}
