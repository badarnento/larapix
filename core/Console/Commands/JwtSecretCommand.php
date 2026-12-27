<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Application\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class JwtSecretCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct('jwt:secret');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Generate a random 64-character JWT_SECRET and write it to .env')
            ->addOption('show', null, InputOption::VALUE_NONE, 'Display the secret instead of modifying .env')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite an existing non-empty JWT_SECRET in .env');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $secret = bin2hex(random_bytes(32));

        if ($input->getOption('show') === true) {
            $output->writeln($secret);

            return Command::SUCCESS;
        }

        return EnvFileWriter::writeKey(
            basePath: $this->app->basePath(),
            envKey: 'JWT_SECRET',
            value: $secret,
            force: $input->getOption('force') === true,
            output: $output,
        );
    }
}
