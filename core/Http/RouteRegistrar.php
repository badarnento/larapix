<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use Closure;

/**
 * Fluent route group registrar returned by Router::prefix(), middleware(), and name().
 */
final class RouteRegistrar
{
    private ?string $prefix = null;

    private ?string $namePrefix = null;

    /** @var list<string> */
    private array $middleware = [];

    public function __construct(
        private readonly Router $router,
    ) {}

    public function prefix(string $prefix): self
    {
        $clone = clone $this;
        $clone->prefix = trim($prefix, '/');

        return $clone;
    }

    /**
     * @param  string|list<string>  $middleware
     */
    public function middleware(string|array $middleware): self
    {
        $clone = clone $this;
        $items = is_array($middleware) ? $middleware : [$middleware];

        foreach ($items as $item) {
            $clone->middleware[] = $item;
        }

        return $clone;
    }

    public function name(string $name): self
    {
        $clone = clone $this;
        $clone->namePrefix = $name;

        return $clone;
    }

    /**
     * @param  Closure(Router): void  $callback
     */
    public function group(Closure $callback): void
    {
        $attributes = [];

        if ($this->prefix !== null && $this->prefix !== '') {
            $attributes['prefix'] = $this->prefix;
        }

        if ($this->middleware !== []) {
            $attributes['middleware'] = $this->middleware;
        }

        if ($this->namePrefix !== null && $this->namePrefix !== '') {
            $attributes['as'] = $this->namePrefix;
        }

        $this->router->group($attributes, $callback);
    }
}
