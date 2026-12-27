<?php

declare(strict_types=1);

namespace Larapix\Core\Database;

use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use Larapix\Core\Contracts\MigrationRunnerInterface;

/**
 * Integrates illuminate/database's native Migrator and DatabaseMigrationRepository
 * so standard Laravel migration files run cleanly without laravel/framework.
 */
final class MigrationRunner implements MigrationRunnerInterface
{
    private ?Migrator $migrator = null;

    private ?DatabaseMigrationRepository $repository = null;

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly string $migrationsPath,
        private readonly string $migrationsTable = 'migrations',
        private readonly ?SchemaResolver $schemas = null,
    ) {}

    /**
     * @param  list<string>|null  $paths
     * @return list<string>
     */
    public function migrate(?array $paths = null): array
    {
        $migrator = $this->migrator();
        $this->ensureRepositoryExists();

        $targetPaths = $paths ?? [$this->migrationsPath];
        $migrated = $migrator->run($targetPaths);

        return array_values($migrated);
    }

    /**
     * @param  list<string>|null  $paths
     * @return list<string>
     */
    public function rollback(int $steps = 0, ?array $paths = null): array
    {
        $migrator = $this->migrator();

        if (! $this->repository()->repositoryExists()) {
            return [];
        }

        $targetPaths = $paths ?? [$this->migrationsPath];
        $options = $steps > 0 ? ['step' => $steps] : [];
        $rolledBack = $migrator->rollback($targetPaths, $options);

        return array_values($rolledBack);
    }

    /**
     * @param  list<string>|null  $paths
     * @return list<array{migration: string, ran: bool, batch: ?int}>
     */
    public function status(?array $paths = null): array
    {
        $migrator = $this->migrator();
        $targetPaths = $paths ?? [$this->migrationsPath];
        $files = $migrator->getMigrationFiles($targetPaths);

        $batches = $this->repository()->repositoryExists()
            ? $this->repository()->getMigrationBatches()
            : [];

        $rows = [];

        foreach (array_keys($files) as $name) {
            $batch = $batches[$name] ?? null;

            $rows[] = [
                'migration' => $name,
                'ran' => $batch !== null,
                'batch' => is_int($batch) ? $batch : null,
            ];
        }

        return $rows;
    }

    private function ensureRepositoryExists(): void
    {
        $schemas = $this->schemas ?? $this->database->schemas();
        $schemas->ensureSchema($this->database->connection(), SchemaResolver::SYSTEM);

        $repository = $this->repository();

        if (! $repository->repositoryExists()) {
            $repository->createRepository();
        }
    }

    private function repository(): DatabaseMigrationRepository
    {
        if ($this->repository === null) {
            $schemas = $this->schemas ?? $this->database->schemas();
            $qualifiedTable = $schemas->table(SchemaResolver::SYSTEM, $this->migrationsTable);

            $this->repository = new DatabaseMigrationRepository(
                $this->database->resolver(),
                $qualifiedTable,
            );
        }

        return $this->repository;
    }

    private function migrator(): Migrator
    {
        if ($this->migrator === null) {
            $this->migrator = new Migrator(
                $this->repository(),
                $this->database->resolver(),
                new Filesystem(),
            );
        }

        return $this->migrator;
    }
}
