<?php

declare(strict_types=1);

namespace Larapi\Extensions\Filesystem;

use Larapi\Core\Application\ConfigurationException;
use Larapi\Core\Extension\AbstractExtension;
use Larapi\Core\Extension\ExtensionContext;

final class FilesystemExtension extends AbstractExtension
{
    public function name(): string
    {
        return 'filesystem';
    }

    public function providedServices(): array
    {
        return [
            StorageInterface::class,
        ];
    }

    public function register(ExtensionContext $context): void
    {
        $driver = is_string($context->option('driver')) ? strtolower(trim($context->option('driver'))) : 'local';

        if ($driver !== 'local') {
            throw new ConfigurationException(sprintf(
                'Unsupported filesystem driver "%s". Built-in driver: local. Bind a custom %s adapter for remote storage.',
                $driver,
                StorageInterface::class,
            ));
        }

        $rootOption = $context->option('root');
        $root = is_string($rootOption) && $rootOption !== ''
            ? $rootOption
            : $context->application()->storagePath('app');

        $context->container()->singleton(
            StorageInterface::class,
            static fn(): StorageInterface => new LocalStorageDriver($root),
        );
    }
}
