<?php

declare(strict_types=1);

namespace Larapix\Core\Database;

use Larapix\Core\Application\ContainerAdapter;
use Larapix\Core\Application\ServiceProvider;
use Larapix\Core\Contracts\ApplicationInterface;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ContainerInterface;
use Larapix\Core\Contracts\MigrationRunnerInterface;
use Larapix\Core\Contracts\SeederRunnerInterface;
use Larapix\Core\Contracts\TransactionManagerInterface;
use Larapix\Core\Http\ResettableRegistry;
use Larapix\Core\Module\ModuleManager;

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

        $container->singleton(
            TransactionManagerInterface::class,
            static fn(): TransactionManagerInterface => $container->make(DatabaseManager::class),
        );

        $container->singleton(MigrationRunner::class, static function () use ($container): MigrationRunner {
            $app = $container->make(ApplicationInterface::class);
            $config = $container->make(ConfigInterface::class);

            return new MigrationRunner(
                database: $container->make(DatabaseManager::class),
                migrationsPath: $app->basePath('database/migrations'),
                migrationsTable: $config->string('database.migrations', 'migrations'),
                schemas: $container->make(SchemaResolver::class),
                config: $config,
                extraPathsResolver: static function () use ($app, $config, $container): array {
                    $paths = $container->make(ModuleManager::class)->migrationPaths();

                    if (
                        $config->bool('features.queue.enabled', false)
                        && strtolower(trim($config->string('features.queue.driver', 'sync'))) === 'database'
                    ) {
                        $queueMigrations = $app->basePath('extensions/Queue/database/migrations');

                        if (is_dir($queueMigrations)) {
                            $paths[] = $queueMigrations;
                        }
                    }

                    return $paths;
                },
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
