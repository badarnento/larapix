<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use Closure;
use Illuminate\Contracts\Events\Dispatcher as IlluminateEventDispatcherContract;
use Illuminate\Routing\CallableDispatcher;
use Illuminate\Routing\Contracts\CallableDispatcher as CallableDispatcherContract;
use Illuminate\Routing\Contracts\ControllerDispatcher as ControllerDispatcherContract;
use Illuminate\Routing\ControllerDispatcher;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router as IlluminateRouter;
use Larapix\Core\Application\ContainerAdapter;
use LogicException;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Response;

/**
 * Instance-injected, worker-safe Router wrapping illuminate/routing.
 * Zero static facades or global route state.
 */
final class Router
{
    private readonly IlluminateRouter $router;

    private readonly ReflectionProperty $originalParameters;

    private readonly ?ReflectionProperty $currentProperty;

    private readonly ?ReflectionProperty $currentRequestProperty;

    public function __construct(
        IlluminateEventDispatcherContract $events,
        ContainerAdapter $container,
    ) {
        $illuminateContainer = $container->underlying();

        if (! $illuminateContainer->bound(CallableDispatcherContract::class)) {
            $illuminateContainer->singleton(
                CallableDispatcherContract::class,
                static fn(): CallableDispatcher => new CallableDispatcher($illuminateContainer),
            );
        }

        if (! $illuminateContainer->bound(ControllerDispatcherContract::class)) {
            $illuminateContainer->singleton(
                ControllerDispatcherContract::class,
                static fn(): ControllerDispatcher => new ControllerDispatcher($illuminateContainer),
            );
        }

        $this->originalParameters = new ReflectionProperty(Route::class, 'originalParameters');
        $this->router = new IlluminateRouter($events, $illuminateContainer);
        $this->currentProperty = property_exists($this->router, 'current')
            ? new ReflectionProperty($this->router, 'current')
            : null;
        $this->currentRequestProperty = property_exists($this->router, 'currentRequest')
            ? new ReflectionProperty($this->router, 'currentRequest')
            : null;
    }

    /**
     * @param  Closure|array{0: class-string, 1: string}|class-string  $action
     */
    public function get(string $uri, Closure|array|string $action): Route
    {
        return $this->router->get($uri, $action);
    }

    /**
     * @param  Closure|array{0: class-string, 1: string}|class-string  $action
     */
    public function post(string $uri, Closure|array|string $action): Route
    {
        return $this->router->post($uri, $action);
    }

    /**
     * @param  Closure|array{0: class-string, 1: string}|class-string  $action
     */
    public function put(string $uri, Closure|array|string $action): Route
    {
        return $this->router->put($uri, $action);
    }

    /**
     * @param  Closure|array{0: class-string, 1: string}|class-string  $action
     */
    public function patch(string $uri, Closure|array|string $action): Route
    {
        return $this->router->patch($uri, $action);
    }

    /**
     * @param  Closure|array{0: class-string, 1: string}|class-string  $action
     */
    public function delete(string $uri, Closure|array|string $action): Route
    {
        return $this->router->delete($uri, $action);
    }

    /**
     * @param  Closure|array{0: class-string, 1: string}|class-string  $action
     */
    public function options(string $uri, Closure|array|string $action): Route
    {
        return $this->router->options($uri, $action);
    }

    /**
     * @param  list<string>  $methods
     * @param  Closure|array{0: class-string, 1: string}|class-string  $action
     */
    public function match(array $methods, string $uri, Closure|array|string $action): Route
    {
        return $this->router->match($methods, $uri, $action);
    }

    /**
     * @param  Closure|array{0: class-string, 1: string}|class-string  $action
     */
    public function any(string $uri, Closure|array|string $action): Route
    {
        return $this->router->any($uri, $action);
    }

    public function prefix(string $prefix): RouteRegistrar
    {
        return (new RouteRegistrar($this))->prefix($prefix);
    }

    /**
     * @param  string|list<string>  $middleware
     */
    public function middleware(string|array $middleware): RouteRegistrar
    {
        return (new RouteRegistrar($this))->middleware($middleware);
    }

    public function name(string $name): RouteRegistrar
    {
        return (new RouteRegistrar($this))->name($name);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  Closure(self): void  $callback
     */
    public function group(array $attributes, Closure $callback): void
    {
        $this->router->group($attributes, function () use ($callback): void {
            $callback($this);
        });
    }

    public function aliasMiddleware(string $name, string $class): self
    {
        $this->router->aliasMiddleware($name, $class);

        return $this;
    }

    /**
     * @param  list<string>  $middleware
     */
    public function middlewareGroup(string $name, array $middleware): self
    {
        $this->router->middlewareGroup($name, $middleware);

        return $this;
    }

    public function loadRoutesFile(string $path): void
    {
        if (! is_file($path) || ! is_readable($path)) {
            return;
        }

        $registrar = require $path;

        if ($registrar instanceof Closure) {
            $registrar($this);
        }
    }

    /**
     * Compiles all registered routes into a serialized Symfony matcher array
     * for instant cold-boot route loading (`php artisan optimize`).
     *
     * @return array<string, mixed>
     */
    public function compileRoutes(): array
    {
        $routes = $this->router->getRoutes();

        if (! $routes instanceof RouteCollection) {
            throw new LogicException('Routes are already compiled or use a non-compilable route collection.');
        }

        /** @var Route $route */
        foreach ($routes->getRoutes() as $route) {
            $uses = $route->getAction()['uses'] ?? null;

            if ($uses instanceof Closure) {
                throw new LogicException(sprintf(
                    'Unable to cache route [%s /%s]: Closure handlers cannot be exported.',
                    implode('|', $route->methods()),
                    ltrim($route->uri(), '/'),
                ));
            }

            foreach ($route->gatherMiddleware() as $middleware) {
                if ($middleware instanceof Closure) {
                    throw new LogicException(sprintf(
                        'Unable to cache route [%s /%s]: Closure middleware cannot be exported.',
                        implode('|', $route->methods()),
                        ltrim($route->uri(), '/'),
                    ));
                }
            }
        }

        $routes->refreshNameLookups();
        $routes->refreshActionLookups();

        /** @var array<string, mixed> $compiled */
        $compiled = $routes->compile();
        $this->assertExportable($compiled);

        return $compiled;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function assertExportable(array $data): void
    {
        foreach ($data as $value) {
            if (is_array($value)) {
                $this->assertExportable($value);
            } elseif (is_object($value)) {
                throw new LogicException(sprintf(
                    'Unable to cache routes: non-exportable object [%s] found in compiled route table.',
                    $value::class,
                ));
            }
        }
    }

    /**
     * Hydrates the router directly from a compiled route cache file when present.
     */
    public function loadCompiledRoutes(string $cacheFile): bool
    {
        if (! is_file($cacheFile) || ! is_readable($cacheFile)) {
            return false;
        }

        /** @var mixed $compiled */
        $compiled = require $cacheFile;

        if (! is_array($compiled) || ! isset($compiled['compiled'], $compiled['attributes'])) {
            return false;
        }

        $this->router->setCompiledRoutes($compiled);

        return true;
    }

    public function dispatch(Request $request): Response
    {
        return $this->router->dispatch($request);
    }

    /**
     * Releases per-request state held by Illuminate's Router (matched route's cached
     * controller instance, current route, and current request) while preserving all
     * registered route definitions across worker requests.
     */
    public function resetRequestState(): void
    {
        $current = $this->router->current();

        if ($current instanceof Route) {
            $current->flushController();
            $current->parameters = null;
            $this->originalParameters->setValue($current, null);
        }

        $this->currentProperty?->setValue($this->router, null);
        $this->currentRequestProperty?->setValue($this->router, null);
    }

    /**
     * Returns structured route definitions for CLI listing and coverage tests.
     *
     * @return list<array{methods: list<string>, uri: string, name: ?string, action: string, middleware: list<string>}>
     */
    public function listRoutes(): array
    {
        $routes = [];

        /** @var Route $route */
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            /** @var list<string> $methods */
            $methods = array_values(array_filter(
                $route->methods(),
                static fn(string $method): bool => $method !== 'HEAD',
            ));

            /** @var list<string> $middleware */
            $middleware = array_values(array_filter(
                $route->gatherMiddleware(),
                static fn(mixed $item): bool => is_string($item),
            ));

            $routes[] = [
                'methods' => $methods,
                'uri' => '/' . ltrim($route->uri(), '/'),
                'name' => $route->getName(),
                'action' => $route->getActionName(),
                'middleware' => $middleware,
            ];
        }

        return $routes;
    }

    public function underlying(): IlluminateRouter
    {
        return $this->router;
    }
}
