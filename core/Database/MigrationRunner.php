<?php

declare(strict_types=1);

namespace Larapix\Core\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\MigrationRunnerInterface;
use RuntimeException;

/**
 * Integrates illuminate/database's native Migrator and DatabaseMigrationRepository
 * with session-level database advisory locks (PostgreSQL pg_try_advisory_lock,
 * MySQL GET_LOCK) to prevent concurrent multi-instance migration races.
 * SQLite is single-file local storage and relies on SQLite's own database busy locking.
 */
final class MigrationRunner implements MigrationRunnerInterface
{
    private const PGSQL_LOCK_KEY = 716420193;

    private const MYSQL_LOCK_NAME = 'larapix_migrations_lock';

    private ?Migrator $migrator = null;

    private ?DatabaseMigrationRepository $repository = null;

    /**
     * @param  (Closure(): list<string>)|null  $extraPathsResolver
     */
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly string $migrationsPath,
        private readonly string $migrationsTable = 'migrations',
        private readonly ?SchemaResolver $schemas = null,
        private readonly int $lockTimeoutSeconds = 15,
        private readonly ?ConfigInterface $config = null,
        private readonly ?Closure $extraPathsResolver = null,
    ) {}

    /**
     * @param  list<string>|null  $paths
     * @return list<string>
     */
    public function migrate(?array $paths = null): array
    {
        return Migration::withConfig($this->config, fn(): array => $this->withMigrationLock(function () use ($paths): array {
            $migrator = $this->migrator();
            $this->ensureRepositoryExists();

            $targetPaths = $this->resolveTargetPaths($paths);
            $migrated = $migrator->run($targetPaths);

            return array_values($migrated);
        }));
    }

    /**
     * @param  list<string>|null  $paths
     * @return list<string>
     */
    public function rollback(int $steps = 0, ?array $paths = null): array
    {
        return Migration::withConfig($this->config, fn(): array => $this->withMigrationLock(function () use ($steps, $paths): array {
            $migrator = $this->migrator();

            if (! $this->repository()->repositoryExists()) {
                return [];
            }

            $targetPaths = $this->resolveTargetPaths($paths);
            $options = $steps > 0 ? ['step' => $steps] : [];
            $rolledBack = $migrator->rollback($targetPaths, $options);

            return array_values($rolledBack);
        }));
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function withMigrationLock(Closure $callback): mixed
    {
        $connection = $this->database->connection();
        $driver = strtolower($connection->getDriverName());

        if ($driver === 'pgsql') {
            return $this->withPostgresAdvisoryLock($connection, $callback);
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            return $this->withMysqlNamedLock($connection, $callback);
        }

        return $callback();
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function withPostgresAdvisoryLock(Connection $connection, Closure $callback): mixed
    {
        $deadline = microtime(true) + max(1, $this->lockTimeoutSeconds);
        $acquired = false;

        while (true) {
            $row = $connection->selectOne('SELECT pg_try_advisory_lock(?) AS locked', [self::PGSQL_LOCK_KEY]);
            $locked = is_object($row) && (bool) ($row->locked ?? false);

            if ($locked) {
                $acquired = true;

                break;
            }

            if (microtime(true) >= $deadline) {
                throw new RuntimeException(sprintf(
                    'Timed out after %d second(s) waiting for PostgreSQL migration advisory lock (%d). Another migration process may be running.',
                    max(1, $this->lockTimeoutSeconds),
                    self::PGSQL_LOCK_KEY,
                ));
            }

            usleep(100_000);
        }

        try {
            return $callback();
        } finally {
            $connection->selectOne('SELECT pg_advisory_unlock(?)', [self::PGSQL_LOCK_KEY]);
        }
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function withMysqlNamedLock(Connection $connection, Closure $callback): mixed
    {
        $timeout = max(1, $this->lockTimeoutSeconds);
        $row = $connection->selectOne('SELECT GET_LOCK(?, ?) AS locked', [self::MYSQL_LOCK_NAME, $timeout]);
        $acquired = is_object($row) && (int) ($row->locked ?? 0) === 1;

        if (! $acquired) {
            throw new RuntimeException(sprintf(
                'Timed out after %d second(s) waiting for MySQL migration lock "%s". Another migration process may be running.',
                $timeout,
                self::MYSQL_LOCK_NAME,
            ));
        }

        try {
            return $callback();
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?)', [self::MYSQL_LOCK_NAME]);
        }
    }

    /**
     * @param  list<string>|null  $paths
     * @return list<array{migration: string, ran: bool, batch: ?int}>
     */
    public function status(?array $paths = null): array
    {
        $migrator = $this->migrator();
        $targetPaths = $this->resolveTargetPaths($paths);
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

    /**
     * @param  list<string>|null  $paths
     * @return list<string>
     */
    private function resolveTargetPaths(?array $paths): array
    {
        if ($paths !== null) {
            return $paths;
        }

        $resolved = [$this->migrationsPath];

        if ($this->extraPathsResolver !== null) {
            foreach (($this->extraPathsResolver)() as $extraPath) {
                if ($extraPath !== '' && is_dir($extraPath)) {
                    $resolved[] = $extraPath;
                }
            }
        }

        return array_values(array_unique($resolved));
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
