<?php

declare(strict_types=1);

namespace Larapi\Core\Database;

use Larapi\Core\Application\ContainerAdapter;
use Larapi\Core\Application\ServiceProvider;
use Larapi\Core\Contracts\ApplicationInterface;
use Larapi\Core\Contracts\ConfigInterface;
use Larapi\Core\Contracts\ContainerInterface;
use Larapi\Core\Contracts\MigrationRunnerInterface;
use Larapi\Core\Contracts\SeederRunnerInterface;
use Larapi\Core\Http\ResettableRegistry;

final class DatabaseServiceProvider extends ServiceProvider
{
    public function register(ContainerInterface $container): void
    {
        $container->singleton(SchemaResolver::class, static function () use ($container): SchemaResolver {
            return new SchemaResolver($container->make(ConfigInterface::class));
        });

        $container->singleton(DatabaseManager::class, static function () use ($container): DatabaseManager {
            $app = $container->make(ApplicationInterface::class);
            $config = $container->make(ConfigInterface::class);
            $adapter = $container->make(ContainerAdapter::class);
            $resettables = $container->make(ResettableRegistry::class);

            $manager = new DatabaseManager(
                config: $config,
                container: $adapter,
                basePath: $app->basePath(),
                schemas: $container->make(SchemaResolver::class),
            );
            $resettables->register($manager);

            return $manager;
        });

        $container->singleton(MigrationRunner::class, static function () use ($container): MigrationRunner {
            $app = $container->make(ApplicationInterface::class);
            $config = $container->make(ConfigInterface::class);

            return new MigrationRunner(
                database: $container->make(DatabaseManager::class),
                migrationsPath: $app->basePath('database/migrations'),
                migrationsTable: $config->string('database.migrations', 'migrations'),
                schemas: $container->make(SchemaResolver::class),
            );
        });

        $container->singleton(
            MigrationRunnerInterface::class,
            static fn(): MigrationRunnerInterface => $container->make(MigrationRunner::class),
        );

        $container->singleton(SeederRunner::class, static function () use ($container): SeederRunner {
            return new SeederRunner($container);
        });

        $container->singleton(
            SeederRunnerInterface::class,
            static fn(): SeederRunnerInterface => $container->make(SeederRunner::class),
        );
    }
}
