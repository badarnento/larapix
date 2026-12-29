<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails\Commands;

use App\Modules\AuditTrails\AuditOutboxProcessor;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Http\ResettableRegistry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class AuditProcessOutboxCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('audit:work');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Process pending transactional audit outbox events asynchronously into audit_trails')
            ->addOption('once', null, InputOption::VALUE_NONE, 'Process a single batch and exit')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Maximum outbox events claimed per batch (defaults to AUDIT_WORKER_BATCH_SIZE)')
            ->addOption('sleep', null, InputOption::VALUE_REQUIRED, 'Seconds to sleep when idle in continuous mode', '2')
            ->addOption('max-batches', null, InputOption::VALUE_REQUIRED, 'Stop after N batches in continuous mode (0 = unlimited)', '0')
            ->addOption('connection', null, InputOption::VALUE_REQUIRED, 'Database connection name (defaults to AUDIT_DB_CONNECTION or default DB)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $once = (bool) $input->getOption('once');
        $rawBatch = $input->getOption('batch');
        $rawSleep = $input->getOption('sleep');
        $rawMaxBatches = $input->getOption('max-batches');
        $rawConnection = $input->getOption('connection');

        $batchSize = null;

        if ($rawBatch !== null && $rawBatch !== '') {
            if (! is_string($rawBatch) || ! ctype_digit($rawBatch) || (int) $rawBatch < 1) {
                $output->writeln('<error>Option --batch must be a positive integer (>= 1).</error>');

                return Command::INVALID;
            }

            $batchSize = (int) $rawBatch;
        }

        $sleepSeconds = is_numeric($rawSleep) ? max(1, (int) $rawSleep) : 2;
        $maxBatches = is_numeric($rawMaxBatches) ? max(0, (int) $rawMaxBatches) : 0;
        $connectionName = is_string($rawConnection) && trim($rawConnection) !== '' ? trim($rawConnection) : null;

        $processor = $this->container->make(AuditOutboxProcessor::class);
        $resettables = $this->container->has(ResettableRegistry::class)
            ? $this->container->make(ResettableRegistry::class)
            : null;

        $batchesRun = 0;

        do {
            $summary = $processor->processBatch($batchSize, connectionName: $connectionName);
            $batchesRun++;

            if ($summary['claimed'] > 0 || $summary['recovered'] > 0 || $once) {
                $output->writeln(sprintf(
                    'Batch #%d: recovered=%d claimed=%d processed=%d retried=%d failed=%d',
                    $batchesRun,
                    $summary['recovered'],
                    $summary['claimed'],
                    $summary['processed'],
                    $summary['retried'],
                    $summary['failed'],
                ));
            }

            $resettables?->resetAll();
            $this->container->forgetScopedInstances();

            if ($once) {
                break;
            }

            if ($maxBatches > 0 && $batchesRun >= $maxBatches) {
                break;
            }

            if ($summary['claimed'] === 0) {
                sleep($sleepSeconds);
            }
        } while (true);

        return Command::SUCCESS;
    }
}
