<?php

declare(strict_types=1);

namespace App\Modules\Auth\RefreshTokens;

use Larapix\Core\Contracts\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class PruneRefreshTokensCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('auth:prune-tokens');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Prune expired/revoked refresh sessions, token history, and expired OTP records')
            ->addOption('days', 'd', InputOption::VALUE_REQUIRED, 'Retention window in days (0 prunes all expired/revoked records immediately)', '30');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawDays = $input->getOption('days');

        if (! is_string($rawDays) || ! ctype_digit($rawDays)) {
            $output->writeln('<error>Option --days must be a non-negative integer.</error>');

            return Command::FAILURE;
        }

        $days = (int) $rawDays;
        $pruned = $this->container->make(RefreshTokenService::class)->prune($days);

        $output->writeln(sprintf('<info>Pruned %d expired/revoked refresh token(s) (retention: %d day(s)).</info>', $pruned, $days));

        return Command::SUCCESS;
    }
}
