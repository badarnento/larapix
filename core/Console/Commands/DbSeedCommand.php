<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\SeederRunnerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class DbSeedCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('db:seed');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Seed the database with records')
            ->addOption('class', null, InputOption::VALUE_REQUIRED, 'The seeder class to run', 'Database\\Seeders\\DatabaseSeeder');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $classOpt = $input->getOption('class');
        $seederClass = is_string($classOpt) && $classOpt !== '' ? $classOpt : 'Database\\Seeders\\DatabaseSeeder';

        if (! class_exists($seederClass)) {
            $output->writeln(sprintf('<error>Seeder class "%s" does not exist.</error>', $seederClass));

            return Command::FAILURE;
        }

        $runner = $this->container->make(SeederRunnerInterface::class);
        $runner->run($seederClass);

        $output->writeln(sprintf('<info>Database seeded using %s.</info>', $seederClass));

        return Command::SUCCESS;
    }
}
