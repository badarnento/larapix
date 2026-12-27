<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Application\RuntimeMode;
use Larapix\Core\Extension\ExtensionManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ExtensionListCommand extends Command
{
    public function __construct(
        private readonly ExtensionManager $extensions,
    ) {
        parent::__construct('extension:list');
    }

    protected function configure(): void
    {
        $this->setDescription('List all optional platform extensions and their activation state');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $extensions = $this->extensions->all();

        if ($extensions === []) {
            $output->writeln('<comment>No extensions registered.</comment>');

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($extensions as $extension) {
            $runtimes = array_map(
                static fn(RuntimeMode $mode): string => $mode->value,
                $extension->supportedRuntimes(),
            );
            $dependencies = $extension->dependencies($this->extensions->optionsFor($extension->name()));

            $rows[] = [
                $extension->name(),
                $this->extensions->isEnabled($extension->name()) ? 'enabled' : 'disabled',
                $this->extensions->isActive($extension->name()) ? 'active' : 'inactive',
                implode(', ', $runtimes),
                $dependencies === [] ? '-' : implode(', ', $dependencies),
            ];
        }

        $table = new Table($output);
        $table
            ->setHeaders(['Extension', 'Config', 'Current Runtime', 'Supported Runtimes', 'Dependencies'])
            ->setRows($rows);
        $table->render();

        return Command::SUCCESS;
    }
}
