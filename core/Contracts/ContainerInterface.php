<?php

declare(strict_types=1);

namespace Larapix\Core\Contracts;

use Closure;
use Psr\Container\ContainerInterface as PsrContainerInterface;

interface ContainerInterface extends PsrContainerInterface
{
    /**
     * @param  Closure|string|null  $concrete
     */
    public function bind(string $abstract, Closure|string|null $concrete = null): void;

    /**
     * @param  Closure|string|null  $concrete
     */
    public function singleton(string $abstract, Closure|string|null $concrete = null): void;

    /**
     * @param  Closure|string|null  $concrete
     */
    public function scoped(string $abstract, Closure|string|null $concrete = null): void;

    public function instance(string $abstract, mixed $instance): mixed;

    /**
     * @template T of object
     *
     * @param  class-string<T>|string  $abstract
     * @param  array<string, mixed>  $parameters
     * @return ($abstract is class-string<T> ? T : mixed)
     */
    public function make(string $abstract, array $parameters = []): mixed;

    public function bound(string $abstract): bool;

    public function resolving(string $abstract, Closure $callback): void;

    public function forgetInstance(string $abstract): void;

    public function forgetScopedInstances(): void;

    public function flush(): void;
}
