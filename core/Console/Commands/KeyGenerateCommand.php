<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Application\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class KeyGenerateCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct('key:generate');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Generate a random 32-byte AES-256 APP_KEY and write it to .env')
            ->addOption('show', null, InputOption::VALUE_NONE, 'Display the key instead of modifying .env')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite an existing non-empty APP_KEY in .env');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $key = 'base64:' . base64_encode(random_bytes(32));

        if ($input->getOption('show') === true) {
            $output->writeln($key);

            return Command::SUCCESS;
        }

        return EnvFileWriter::writeKey(
            basePath: $this->app->basePath(),
            envKey: 'APP_KEY',
            value: $key,
            force: $input->getOption('force') === true,
            output: $output,
        );
    }
}
