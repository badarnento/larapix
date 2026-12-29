<?php

declare(strict_types=1);

namespace App\Modules\SystemSettings\Commands;

use App\Modules\SystemSettings\SystemSettingsException;
use App\Modules\SystemSettings\SystemSettingsService;
use Larapix\Core\Contracts\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class SettingsCacheClearCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('settings:cache-clear');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Clear cached SystemSettings entries across workers')
            ->addOption('group', null, InputOption::VALUE_REQUIRED, 'Optional setting group (requires --key)')
            ->addOption('key', null, InputOption::VALUE_REQUIRED, 'Optional setting key (requires --group)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawGroup = $input->getOption('group');
        $rawKey = $input->getOption('key');
        $group = is_string($rawGroup) && trim($rawGroup) !== '' ? trim($rawGroup) : null;
        $key = is_string($rawKey) && trim($rawKey) !== '' ? trim($rawKey) : null;

        if (($group !== null) !== ($key !== null)) {
            $output->writeln('<error>Both --group and --key must be provided together, or omit both to invalidate all SystemSettings caches.</error>');

            return Command::INVALID;
        }

        try {
            $this->container->make(SystemSettingsService::class)->clearCache($group, $key);
        } catch (SystemSettingsException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::INVALID;
        }

        if ($group !== null && $key !== null) {
            $output->writeln(sprintf('<info>Cleared cache for setting "%s.%s".</info>', strtolower($group), strtolower($key)));
        } else {
            $output->writeln('<info>Invalidated all SystemSettings caches.</info>');
        }

        return Command::SUCCESS;
    }
}
