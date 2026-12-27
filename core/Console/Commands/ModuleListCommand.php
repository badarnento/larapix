<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Module\ModuleManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ModuleListCommand extends Command
{
    public function __construct(
        private readonly ModuleManager $modules,
    ) {
        parent::__construct('module:list');
    }

    protected function configure(): void
    {
        $this->setDescription('List all discovered application modules and their status');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $modules = $this->modules->all();

        if ($modules === []) {
            $output->writeln('<comment>No modules discovered.</comment>');

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($modules as $manifest) {
            $rows[] = [
                $manifest->name,
                $manifest->version,
                $manifest->enabled ? 'enabled' : 'disabled',
                $manifest->dependencies === [] ? '-' : implode(', ', $manifest->dependencies),
                (string) count($manifest->providers),
            ];
        }

        $table = new Table($output);
        $table
            ->setHeaders(['Module', 'Version', 'Status', 'Dependencies', 'Providers'])
            ->setRows($rows);
        $table->render();

        return Command::SUCCESS;
    }
}
