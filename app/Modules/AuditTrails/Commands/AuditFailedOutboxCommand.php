<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails\Commands;

use App\Modules\AuditTrails\AuditTrailRepository;
use Larapix\Core\Contracts\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class AuditFailedOutboxCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('audit:failed');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Inspect failed audit outbox events awaiting operator review or retry')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum failed events to display', '50')
            ->addOption('connection', null, InputOption::VALUE_REQUIRED, 'Database connection name (defaults to AUDIT_DB_CONNECTION or default DB)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawLimit = $input->getOption('limit');
        $rawConnection = $input->getOption('connection');
        $limit = is_numeric($rawLimit) ? max(1, min(500, (int) $rawLimit)) : 50;
        $connectionName = is_string($rawConnection) && trim($rawConnection) !== '' ? trim($rawConnection) : null;

        $records = $this->container->make(AuditTrailRepository::class)->listFailedOutbox($limit, $connectionName);

        if ($records === []) {
            $output->writeln('<info>No failed audit outbox events found.</info>');

            return Command::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['ID', 'Event ID', 'Module', 'Entity', 'Event', 'Attempts', 'Last Error']);

        foreach ($records as $record) {
            $table->addRow([
                (string) $record->id,
                $record->eventId,
                $record->module,
                $record->entityType . '#' . $record->entityId,
                $record->event,
                $record->attempts . '/' . $record->maxAttempts,
                mb_substr((string) ($record->lastError ?? ''), 0, 80),
            ]);
        }

        $table->render();

        return Command::SUCCESS;
    }
}
