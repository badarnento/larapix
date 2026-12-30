<?php

declare(strict_types=1);

namespace Larapix\Extensions\Queue\Commands;

use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Extensions\Queue\QueueWorker;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class QueueWorkCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('queue:work');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Process jobs from the configured queue asynchronously')
            ->addOption('queue', null, InputOption::VALUE_REQUIRED, 'Queue name to process', 'default')
            ->addOption('once', null, InputOption::VALUE_NONE, 'Process currently available jobs and exit')
            ->addOption('max-jobs', null, InputOption::VALUE_REQUIRED, 'Maximum jobs to process before exiting (0 = unlimited in continuous mode)', '0')
            ->addOption('sleep', null, InputOption::VALUE_REQUIRED, 'Seconds to sleep when queue is empty in continuous mode', '2');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $queue = trim((string) $input->getOption('queue'));
        $queue = $queue !== '' ? $queue : 'default';
        $once = (bool) $input->getOption('once');
        $rawMaxJobs = trim((string) $input->getOption('max-jobs'));
        $rawSleep = trim((string) $input->getOption('sleep'));

        if (! ctype_digit($rawMaxJobs)) {
            $output->writeln('<error>Option --max-jobs must be a non-negative integer.</error>');

            return Command::INVALID;
        }

        if (! ctype_digit($rawSleep) || (int) $rawSleep < 1) {
            $output->writeln('<error>Option --sleep must be a positive integer (>= 1).</error>');

            return Command::INVALID;
        }

        $maxJobs = (int) $rawMaxJobs;
        $sleepSeconds = (int) $rawSleep;
        $workerId = 'qworker-' . (getmypid() ?: '0');
        $worker = $this->container->make(QueueWorker::class);

        if ($once) {
            $processed = $worker->work($queue, $maxJobs, $workerId);
            $output->writeln(sprintf('<info>Processed %d job(s) from queue "%s".</info>', $processed, $queue));

            return Command::SUCCESS;
        }

        $totalProcessed = 0;

        while (true) {
            $remaining = $maxJobs > 0 ? max(1, $maxJobs - $totalProcessed) : 100;
            $batchCount = $worker->work($queue, $remaining, $workerId);
            $totalProcessed += $batchCount;

            if ($batchCount > 0) {
                $output->writeln(sprintf('<info>Processed %d job(s) from queue "%s" (total=%d).</info>', $batchCount, $queue, $totalProcessed));
            }

            if ($maxJobs > 0 && $totalProcessed >= $maxJobs) {
                return Command::SUCCESS;
            }

            if ($batchCount === 0) {
                sleep($sleepSeconds);
            }
        }
    }
}
