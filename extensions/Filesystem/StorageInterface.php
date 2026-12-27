<?php

declare(strict_types=1);

namespace Larapix\Extensions\Filesystem;

interface StorageInterface
{
    public function put(string $path, string $contents): bool;

    public function get(string $path): ?string;

    public function exists(string $path): bool;

    public function delete(string $path): bool;

    /**
     * @return list<string>
     */
    public function files(string $directory = ''): array;
}
