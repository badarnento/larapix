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

final class SettingsSetCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('settings:set');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Create or update a dynamic SystemSettings entry')
            ->addArgument('group', InputArgument::REQUIRED, 'Setting group')
            ->addArgument('key', InputArgument::REQUIRED, 'Setting key')
            ->addArgument('value', InputArgument::REQUIRED, 'Setting value')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Value type: string|integer|float|boolean|json', 'string')
            ->addOption('public', null, InputOption::VALUE_NONE, 'Mark setting as publicly readable')
            ->addOption('private', null, InputOption::VALUE_NONE, 'Mark setting as private')
            ->addOption('encrypt', null, InputOption::VALUE_NONE, 'Encrypt setting value at rest')
            ->addOption('allow-plaintext-downgrade', null, InputOption::VALUE_NONE, 'Explicitly allow downgrading an encrypted setting to plaintext')
            ->addOption('description', null, InputOption::VALUE_REQUIRED, 'Optional description');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $group = (string) $input->getArgument('group');
        $key = (string) $input->getArgument('key');
        $value = (string) $input->getArgument('value');
        $type = (string) $input->getOption('type');
        $markPublic = (bool) $input->getOption('public');
        $markPrivate = (bool) $input->getOption('private');
        $markEncrypted = (bool) $input->getOption('encrypt');
        $allowDowngrade = (bool) $input->getOption('allow-plaintext-downgrade');
        $rawDescription = $input->getOption('description');
        $descriptionProvided = $rawDescription !== null;
        $description = is_string($rawDescription) ? $rawDescription : null;

        if ($markPublic && $markPrivate) {
            $output->writeln('<error>Options --public and --private cannot be used together.</error>');

            return Command::INVALID;
        }

        if ($markEncrypted && $allowDowngrade) {
            $output->writeln('<error>Options --encrypt and --allow-plaintext-downgrade cannot be used together.</error>');

            return Command::INVALID;
        }

        // Preserve existing flags when omitted on update; require explicit opt-in to downgrade encryption
        $isPublic = $markPublic ? true : ($markPrivate ? false : null);
        $isEncrypted = $markEncrypted ? true : ($allowDowngrade ? false : null);

        try {
            $record = $this->container->make(SystemSettingsService::class)->set(
                group: $group,
                key: $key,
                value: $value,
                type: $type,
                description: $description,
                descriptionProvided: $descriptionProvided,
                isPublic: $isPublic,
                isEncrypted: $isEncrypted,
                updatedBy: 'cli',
                allowCliStringCoercion: true,
                allowEncryptionDowngrade: $allowDowngrade,
            );
        } catch (SystemSettingsException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::INVALID;
        }

        $output->writeln(sprintf(
            '<info>Saved setting %s.%s</info> (type=%s, revision=%d, %s%s)',
            $record->group,
            $record->key,
            $record->valueType->value,
            $record->revision,
            $record->isPublic ? 'public' : 'private',
            $record->isEncrypted ? ', encrypted' : '',
        ));

        return Command::SUCCESS;
    }
}
