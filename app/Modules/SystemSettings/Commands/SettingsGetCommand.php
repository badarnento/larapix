<?php

declare(strict_types=1);

namespace App\Modules\SystemSettings\Commands;

use App\Modules\SystemSettings\SystemSettingsException;
use App\Modules\SystemSettings\SystemSettingsService;
use Larapix\Core\Contracts\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class SettingsGetCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('settings:get');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Inspect a SystemSettings entry (encrypted values masked unless --decrypt is passed)')
            ->addArgument('group', InputArgument::REQUIRED, 'Setting group')
            ->addArgument('key', InputArgument::REQUIRED, 'Setting key')
            ->addOption('decrypt', null, InputOption::VALUE_NONE, 'Decrypt encrypted setting value for operator inspection');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $group = (string) $input->getArgument('group');
        $key = (string) $input->getArgument('key');
        $decrypt = (bool) $input->getOption('decrypt');

        try {
            $record = $this->container->make(SystemSettingsService::class)->getOrFail($group, $key, $decrypt);
        } catch (SystemSettingsException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return $exception->statusCode === 422 ? Command::INVALID : Command::FAILURE;
        }

        $displayValue = is_array($record->value)
            ? json_encode($record->value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (is_bool($record->value) ? ($record->value ? 'true' : 'false') : (string) ($record->value ?? 'null'));

        $output->writeln(sprintf(
            '%s.%s (%s, %s%s): %s',
            $record->group,
            $record->key,
            $record->valueType->value,
            $record->isPublic ? 'public' : 'private',
            $record->isEncrypted ? ', encrypted' : '',
            $displayValue,
        ));

        return Command::SUCCESS;
    }
}
