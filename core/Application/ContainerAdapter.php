<?php

declare(strict_types=1);

namespace Larapix\Core\Application;

use Closure;
use Illuminate\Container\Container as IlluminateContainer;
use Larapix\Core\Contracts\ContainerInterface;

final class ContainerAdapter implements ContainerInterface
{
    private IlluminateContainer $container;

    public function __construct(?IlluminateContainer $container = null)
    {
        $this->container = $container ?? new IlluminateContainer();
    }

    /**
     * @param  Closure|string|null  $concrete
     */
    public function bind(string $abstract, Closure|string|null $concrete = null): void
    {
        $this->container->bind($abstract, $concrete);
    }

    /**
     * @param  Closure|string|null  $concrete
     */
    public function singleton(string $abstract, Closure|string|null $concrete = null): void
    {
        $this->container->singleton($abstract, $concrete);
    }

    /**
     * @param  Closure|string|null  $concrete
     */
    public function scoped(string $abstract, Closure|string|null $concrete = null): void
    {
        $this->container->scoped($abstract, $concrete);
    }

    public function instance(string $abstract, mixed $instance): mixed
    {
        return $this->container->instance($abstract, $instance);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>|string  $abstract
     * @param  array<string, mixed>  $parameters
     * @return ($abstract is class-string<T> ? T : mixed)
     */
    public function make(string $abstract, array $parameters = []): mixed
    {
        return $this->container->make($abstract, $parameters);
    }

    public function get(string $id): mixed
    {
        return $this->container->get($id);
    }

    public function has(string $id): bool
    {
        return $this->container->has($id);
    }

    public function bound(string $abstract): bool
    {
        return $this->container->bound($abstract);
    }

    public function resolving(string $abstract, Closure $callback): void
    {
        $this->container->resolving($abstract, $callback);
    }

    public function forgetInstance(string $abstract): void
    {
        $this->container->forgetInstance($abstract);
    }

    public function forgetScopedInstances(): void
    {
        $this->container->forgetScopedInstances();
    }

    public function flush(): void
    {
        $this->container->flush();
    }

    /**
     * Internal escape hatch exclusively for Larapix Core/Infrastructure adapters
     * that integrate directly with Illuminate components (e.g. Router, Events).
     */
    public function underlying(): IlluminateContainer
    {
        return $this->container;
    }
}
