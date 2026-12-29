<?php

declare(strict_types=1);

namespace Larapix\Core\Database;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Capsule\Manager as CapsuleManager;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\ContainerAdapter;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ResettableInterface;
use Larapix\Core\Contracts\TransactionManagerInterface;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Lazy Illuminate Database & Eloquent manager.
 *
 * Connections are registered without opening PDO sockets during bootstrap;
 * actual database connections are established only on first query execution.
 * Implements ResettableInterface to roll back any leaked transactions between worker requests.
 */
final class DatabaseManager implements ResettableInterface, TransactionManagerInterface
{
    private ?CapsuleManager $capsule = null;

    private bool $booted = false;

    private readonly SchemaResolver $schemas;

    public function __construct(
        private readonly ConfigInterface $config,
        private readonly ContainerAdapter $container,
        private readonly string $basePath,
        ?SchemaResolver $schemas = null,
    ) {
        $this->schemas = $schemas ?? new SchemaResolver($config);
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $underlying = $this->container->underlying();

        if (! $underlying->bound('db.transactions')) {
            $underlying->singleton('db.transactions', static fn(): DatabaseTransactionsManager => new DatabaseTransactionsManager());
        }

        $capsule = new CapsuleManager($underlying);
        $defaultConnection = $this->config->string('database.default', 'pgsql');
        $connections = $this->config->array('database.connections', []);

        if (! isset($connections[$defaultConnection]) || ! is_array($connections[$defaultConnection])) {
            throw new ConfigurationException(sprintf(
                'Default database connection "%s" is not configured in config/database.php.',
                $defaultConnection,
            ));
        }

        foreach ($connections as $name => $settings) {
            if (! is_string($name) || ! is_array($settings)) {
                continue;
            }

            $normalized = $this->normalizeConnectionConfig($settings, $name === $defaultConnection);
            $capsule->addConnection($normalized, $name);

            if ($name === $defaultConnection) {
                $capsule->addConnection($normalized, 'default');
            }
        }

        $capsule->getDatabaseManager()->setDefaultConnection($defaultConnection);

        if ($this->container->has(Dispatcher::class)) {
            $capsule->setEventDispatcher($this->container->make(Dispatcher::class));
        }

        $capsule->bootEloquent();

        $this->capsule = $capsule;
        $this->booted = true;
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    public function inTransaction(?string $name = null): bool
    {
        if (! $this->booted) {
            return false;
        }

        return $this->connection($name)->transactionLevel() > 0;
    }

    /**
     * Registers a callback to execute strictly after the outermost active transaction commits
     * (or immediately when no transaction is active). Automatically discarded on rollback.
     *
     * @param  Closure(): void  $callback
     */
    public function afterCommit(Closure $callback, ?string $name = null): void
    {
        $connection = $this->connection($name);

        if ($connection->transactionLevel() === 0) {
            $callback();

            return;
        }

        $connection->afterCommit($callback);
    }

    public function connection(?string $name = null): Connection
    {
        $this->boot();

        /** @var CapsuleManager $capsule */
        $capsule = $this->capsule;

        return $capsule->getConnection($name);
    }

    public function schemas(): SchemaResolver
    {
        return $this->schemas;
    }

    public function table(string $logicalSchema, string $table, ?string $connection = null): string
    {
        return $this->schemas->table($logicalSchema, $table, $connection);
    }

    public function schema(?string $name = null): SchemaBuilder
    {
        return $this->connection($name)->getSchemaBuilder();
    }

    /**
     * Performs a lightweight, timeout-bounded connectivity check without exposing driver internals.
     */
    public function ping(?string $connection = null, int $timeoutSeconds = 3): bool
    {
        try {
            $conn = $this->connection($connection);
            $driver = strtolower($conn->getDriverName());
            $timeoutMs = max(1, $timeoutSeconds) * 1000;

            if ($driver === 'pgsql') {
                $conn->transaction(static function (Connection $tx) use ($timeoutMs): void {
                    $tx->statement('SET LOCAL statement_timeout = ' . $timeoutMs);
                    $tx->select('SELECT 1');
                });

                return true;
            }

            $conn->select('SELECT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(Connection): T  $callback
     * @return T
     */
    public function transaction(Closure $callback, ?string $connection = null): mixed
    {
        $conn = $this->connection($connection);

        return $conn->transaction(static fn() => $callback($conn));
    }

    public function resolver(): ConnectionResolverInterface
    {
        $this->boot();

        /** @var CapsuleManager $capsule */
        $capsule = $this->capsule;

        return $capsule->getDatabaseManager();
    }

    public function runInTransaction(Closure $callback): mixed
    {
        return $this->transaction(static fn(Connection $connection): mixed => $callback());
    }

    public function disconnectAll(): void
    {
        if (! $this->booted || $this->capsule === null) {
            return;
        }

        foreach ($this->capsule->getDatabaseManager()->getConnections() as $connection) {
            $connection->disconnect();
        }
    }

    /**
     * Resets per-request connection state (query log, duration counters, record modification flags)
     * and rolls back any leaked uncommitted transactions (including raw PDO transactions)
     * so persistent FrankenPHP workers never poison subsequent requests.
     */
    public function reset(): void
    {
        if (! $this->booted || $this->capsule === null) {
            return;
        }

        /** @var list<Throwable> $failures */
        $failures = [];

        foreach ($this->capsule->getDatabaseManager()->getConnections() as $connection) {
            $connection->flushQueryLog();
            $connection->disableQueryLog();
            $connection->resetTotalQueryDuration();
            $connection->allowQueryDurationHandlersToRunAgain();
            $connection->forgetRecordModificationState();

            while ($connection->transactionLevel() > 0) {
                try {
                    $connection->rollBack();
                } catch (Throwable $exception) {
                    $failures[] = $exception;

                    break;
                }
            }

            // Catch unmanaged raw PDO transactions started directly via $connection->getPdo()->beginTransaction()
            try {
                $pdo = $connection->getRawPdo();

                if ($pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (Throwable $exception) {
                $failures[] = $exception;
            }
        }

        if ($failures !== []) {
            throw new RuntimeException(
                'Failed to roll back leaked database transaction(s): ' . $failures[0]->getMessage(),
                0,
                $failures[0],
            );
        }

        $underlying = $this->container->underlying();
        if ($underlying->bound('db.transactions')) {
            $underlying->instance('db.transactions', new DatabaseTransactionsManager());
            foreach ($this->capsule->getDatabaseManager()->getConnections() as $connection) {
                $connection->setTransactionManager($underlying->make('db.transactions'));
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $settings
     * @return array<array-key, mixed>
     */
    private function normalizeConnectionConfig(array $settings, bool $isDefaultConnection = false): array
    {
        $driver = is_string($settings['driver'] ?? null) ? strtolower($settings['driver']) : '';

        if ($driver === 'sqlite' && is_string($settings['database'] ?? null)) {
            $dbPath = $settings['database'];

            if ($dbPath !== ':memory:' && ! str_starts_with($dbPath, '/')) {
                $fullPath = rtrim($this->basePath, '/') . '/' . ltrim($dbPath, '/');

                if ($isDefaultConnection) {
                    $dir = dirname($fullPath);

                    if (! is_dir($dir)) {
                        mkdir($dir, 0775, true);
                    }

                    if (! is_file($fullPath)) {
                        touch($fullPath);
                    }
                }

                $settings['database'] = $fullPath;
            }
        }

        if ($driver === 'pgsql' && (! is_string($settings['search_path'] ?? null) || trim($settings['search_path']) === '')) {
            $settings['search_path'] = $this->schemas->searchPath();
        }

        $settings['_larapix_schemas'] = [
            'enabled' => $this->schemas->isEnabledForDriver($driver),
            'definitions' => $this->schemas->definitions(),
        ];

        return $settings;
    }
}
