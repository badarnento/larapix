<?php

declare(strict_types=1);

namespace Larapix\Core\Http;

use Closure;
use Illuminate\Http\Request as IlluminateRequest;
use Larapix\Core\Application\ContainerAdapter;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Shared HTTP Kernel used identically across PHP Built-in Server,
 * FrankenPHP Classic, FrankenPHP Worker, and PHP-FPM + Nginx.
 *
 * Pre-compiles the global middleware stack once per kernel lifecycle so
 * persistent worker requests incur zero Pipeline/container rebuild overhead.
 */
final class HttpKernel
{
    /** @var (Closure(Request): Response)|null */
    private ?Closure $compiledPipeline = null;

    /**
     * @param  list<class-string>  $globalMiddleware
     */
    public function __construct(
        private readonly ContainerAdapter $container,
        private readonly Router $router,
        private readonly ExceptionRenderer $exceptions,
        private readonly RequestContext $context,
        private readonly ResettableRegistry $resettables,
        private array $globalMiddleware = [],
    ) {}

    public function handle(Request $request): Response
    {
        $this->container->instance(Request::class, $request);
        $this->container->instance(IlluminateRequest::class, $request);

        $incomingId = $request->headers->get('X-Request-Id');
        $this->context->initialize(is_string($incomingId) ? trim($incomingId) : null);
        $request->headers->set('X-Request-Id', $this->context->requestId());

        try {
            $pipeline = $this->compiledPipeline ??= $this->buildPipeline();
            $response = $pipeline($request);
        } catch (Throwable $exception) {
            $response = $this->exceptions->render($exception);
        }

        if (! $response->headers->has('X-Request-Id')) {
            $response->headers->set('X-Request-Id', $this->context->requestId());
        }

        return $response;
    }

    /**
     * Must always be invoked inside a finally block by every runtime adapter.
     * Attempts all resets, clears router-owned controller/request references, and
     * unconditionally flushes scoped container bindings and Request instances.
     */
    public function terminate(Request $request, ?Response $response = null): void
    {
        try {
            $this->resettables->resetAll();
        } finally {
            $this->router->resetRequestState();
            $this->container->forgetScopedInstances();
            $this->container->forgetInstance(Request::class);
            $this->container->forgetInstance(IlluminateRequest::class);
        }
    }

    /**
     * @param  class-string  $middleware
     */
    public function prependMiddleware(string $middleware): self
    {
        array_unshift($this->globalMiddleware, $middleware);
        $this->compiledPipeline = null;

        return $this;
    }

    /**
     * @param  class-string  $middleware
     */
    public function pushMiddleware(string $middleware): self
    {
        $this->globalMiddleware[] = $middleware;
        $this->compiledPipeline = null;

        return $this;
    }

    /**
     * @return list<class-string>
     */
    public function globalMiddleware(): array
    {
        return $this->globalMiddleware;
    }

    /**
     * @return Closure(Request): Response
     */
    private function buildPipeline(): Closure
    {
        $next = function (Request $passable): Response {
            try {
                return $this->router->dispatch($passable);
            } catch (Throwable $exception) {
                return $this->exceptions->render($exception);
            }
        };

        foreach (array_reverse($this->globalMiddleware) as $middlewareClass) {
            $middleware = $this->container->make($middlewareClass);
            $callable = [$middleware, 'handle'];

            if (! is_callable($callable)) {
                throw new RuntimeException(sprintf('Middleware "%s" must implement a callable handle() method.', $middlewareClass));
            }

            $previous = $next;

            $next = static function (Request $passable) use ($callable, $previous): Response {
                /** @var Response $response */
                $response = $callable($passable, $previous);

                return $response;
            };
        }

        return $next;
    }
}
