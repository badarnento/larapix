<?php

declare(strict_types=1);

namespace Larapix\Core\Contracts;

interface MigrationRunnerInterface
{
    /**
     * @param  list<string>|null  $paths
     * @return list<string>
     */
    public function migrate(?array $paths = null): array;

    /**
     * Rolls back the last migration batch when $steps <= 0, or the specified number of migrations when $steps > 0.
     *
     * @param  list<string>|null  $paths
     * @return list<string>
     */
    public function rollback(int $steps = 0, ?array $paths = null): array;

    /**
     * @param  list<string>|null  $paths
     * @return list<array{migration: string, ran: bool, batch: ?int}>
     */
    public function status(?array $paths = null): array;
}
