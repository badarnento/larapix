<?php

declare(strict_types=1);

namespace Larapix\Core\Database;

use Closure;
use Illuminate\Database\Capsule\Manager as CapsuleManager;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\ContainerAdapter;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\ResettableInterface;
use RuntimeException;
use Throwable;

/**
 * Lazy Illuminate Database & Eloquent manager.
 *
 * Connections are registered without opening PDO sockets during bootstrap;
 * actual database connections are established only on first query execution.
 * Implements ResettableInterface to roll back any leaked transactions between worker requests.
 */
final class DatabaseManager implements ResettableInterface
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

        $capsule = new CapsuleManager($this->container->underlying());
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
        $capsule->bootEloquent();

        $this->capsule = $capsule;
        $this->booted = true;
    }

    public function isBooted(): bool
    {
        return $this->booted;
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
     * Performs a lightweight connectivity check without exposing driver internals.
     */
    public function ping(?string $connection = null): bool
    {
        try {
            $this->connection($connection)->select('SELECT 1');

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
     * Rolls back any leaked uncommitted transactions at the end of a request
     * so persistent FrankenPHP workers never poison subsequent requests.
     * Surfaces rollback failures instead of silently swallowing them.
     */
    public function reset(): void
    {
        if (! $this->booted || $this->capsule === null) {
            return;
        }

        /** @var list<Throwable> $failures */
        $failures = [];

        foreach ($this->capsule->getDatabaseManager()->getConnections() as $connection) {
            while ($connection->transactionLevel() > 0) {
                try {
                    $connection->rollBack();
                } catch (Throwable $exception) {
                    $failures[] = $exception;

                    break;
                }
            }
        }

        if ($failures !== []) {
            throw new RuntimeException(
                'Failed to roll back leaked database transaction(s): ' . $failures[0]->getMessage(),
                0,
                $failures[0],
            );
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
