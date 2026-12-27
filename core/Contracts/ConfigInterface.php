<?php

declare(strict_types=1);

namespace Larapix\Core\Contracts;

interface ConfigInterface
{
    public function has(string $key): bool;

    public function get(string $key, mixed $default = null): mixed;

    public function string(string $key, ?string $default = null): string;

    public function int(string $key, ?int $default = null): int;

    public function bool(string $key, ?bool $default = null): bool;

    /**
     * @param  array<array-key, mixed>|null  $default
     * @return array<array-key, mixed>
     */
    public function array(string $key, ?array $default = null): array;

    public function set(string $key, mixed $value): void;

    /**
     * @return array<string, mixed>
     */
    public function all(): array;
}
