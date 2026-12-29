<?php

declare(strict_types=1);

namespace App\Modules\Codebook\Commands;

use App\Modules\Codebook\CodebookException;
use App\Modules\Codebook\CodebookService;
use Larapix\Core\Contracts\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class CodebookCacheClearCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('codebook:cache-clear');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Clear cached Codebook lookups across workers')
            ->addOption('set', null, InputOption::VALUE_REQUIRED, 'Optional codebook set code to invalidate');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawSet = $input->getOption('set');
        $setCode = is_string($rawSet) && trim($rawSet) !== '' ? trim($rawSet) : null;

        try {
            $this->container->make(CodebookService::class)->clearCache($setCode);
        } catch (CodebookException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::INVALID;
        }

        if ($setCode !== null) {
            $output->writeln(sprintf('<info>Cleared Codebook cache for set "%s".</info>', strtolower($setCode)));
        } else {
            $output->writeln('<info>Invalidated all Codebook caches.</info>');
        }

        return Command::SUCCESS;
    }
}
