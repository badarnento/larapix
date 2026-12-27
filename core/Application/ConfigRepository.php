<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

use Illuminate\Config\Repository;
use Larapix\Core\Contracts\ConfigInterface;

final class ConfigRepository implements ConfigInterface
{
    private Repository $repository;

    /**
     * @param  array<string, mixed>  $items
     */
    public function __construct(array $items = [])
    {
        $this->repository = new Repository($items);
    }

    public function has(string $key): bool
    {
        return $this->repository->has($key);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->repository->get($key, $default);
    }

    public function string(string $key, ?string $default = null): string
    {
        if (! $this->has($key)) {
            if ($default !== null) {
                return $default;
            }

            throw ConfigurationException::missingKey($key);
        }

        $value = $this->get($key);

        if ($value === null && $default !== null) {
            return $default;
        }

        if (! is_string($value)) {
            throw ConfigurationException::invalidType($key, 'string', $value);
        }

        return $value;
    }

    public function int(string $key, ?int $default = null): int
    {
        if (! $this->has($key)) {
            if ($default !== null) {
                return $default;
            }

            throw ConfigurationException::missingKey($key);
        }

        $value = $this->get($key);

        if ($value === null && $default !== null) {
            return $default;
        }

        if (! is_int($value)) {
            throw ConfigurationException::invalidType($key, 'int', $value);
        }

        return $value;
    }

    public function bool(string $key, ?bool $default = null): bool
    {
        if (! $this->has($key)) {
            if ($default !== null) {
                return $default;
            }

            throw ConfigurationException::missingKey($key);
        }

        $value = $this->get($key);

        if ($value === null && $default !== null) {
            return $default;
        }

        if (! is_bool($value)) {
            throw ConfigurationException::invalidType($key, 'bool', $value);
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>|null  $default
     * @return array<array-key, mixed>
     */
    public function array(string $key, ?array $default = null): array
    {
        if (! $this->has($key)) {
            if ($default !== null) {
                return $default;
            }

            throw ConfigurationException::missingKey($key);
        }

        $value = $this->get($key);

        if ($value === null && $default !== null) {
            return $default;
        }

        if (! is_array($value)) {
            throw ConfigurationException::invalidType($key, 'array', $value);
        }

        return $value;
    }

    public function set(string $key, mixed $value): void
    {
        $this->repository->set($key, $value);
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        /** @var array<string, mixed> $all */
        $all = $this->repository->all();

        return $all;
    }
}
