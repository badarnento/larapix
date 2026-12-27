<?php

declare(strict_types=1);

namespace Larapix\Core\Runtime;

use Closure;
use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\ResponseEmitter;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Persistent FrankenPHP Worker Mode runtime adapter.
 *
 * Wraps every request in try/finally calling HttpKernel::terminate(),
 * retires immediately if cleanup fails to restore isolation, and recycles
 * gracefully after maxRequests iterations.
 */
final class FrankenPhpWorkerRuntime implements HttpRuntimeInterface
{
    private int $handledRequests = 0;

    private bool $retiredDueToCleanupFailure = false;

    private ?Throwable $lastCleanupError = null;

    /**
     * @param  int  $maxRequests  0 for unlimited, >0 to recycle worker gracefully after N requests
     * @param  (Closure(Closure(): void): bool)|null  $loopRunner  Injectable loop runner for testing; defaults to frankenphp_handle_request()
     * @param  (Closure(): Request)|null  $requestFactory  Injectable request capture factory for testing
     */
    public function __construct(
        private readonly HttpKernel $kernel,
        private readonly ResponseEmitter $emitter,
        private readonly int $maxRequests = 1000,
        private readonly ?Closure $loopRunner = null,
        private readonly ?Closure $requestFactory = null,
    ) {}

    public function name(): string
    {
        return 'frankenphp:worker';
    }

    public function isPersistent(): bool
    {
        return true;
    }

    public function handleOnce(Request $request): Response
    {
        $response = null;

        try {
            $response = $this->kernel->handle($request);

            return $response;
        } finally {
            $this->kernel->terminate($request, $response);
        }
    }

    public function run(): int
    {
        $runner = $this->resolveLoopRunner();
        $requestFactory = $this->requestFactory ?? static fn(): Request => Request::capture();
        $this->handledRequests = 0;
        $this->retiredDueToCleanupFailure = false;
        $this->lastCleanupError = null;

        $handler = function () use ($requestFactory): void {
            $request = $requestFactory();
            $response = null;

            try {
                $response = $this->kernel->handle($request);
                $this->emitter->emit($response);
            } finally {
                try {
                    $this->kernel->terminate($request, $response);
                } catch (Throwable $cleanupFailure) {
                    $this->retiredDueToCleanupFailure = true;
                    $this->lastCleanupError = $cleanupFailure;
                }
            }
        };

        while (true) {
            if ($this->maxRequests > 0 && $this->handledRequests >= $this->maxRequests) {
                break;
            }

            $keepRunning = $runner($handler);
            $this->handledRequests++;

            if ($this->handledRequests % 100 === 0) {
                gc_collect_cycles();
            }

            if ($this->retiredDueToCleanupFailure || ! $keepRunning) {
                break;
            }
        }

        return $this->retiredDueToCleanupFailure ? 1 : 0;
    }

    public function handledRequests(): int
    {
        return $this->handledRequests;
    }

    public function maxRequests(): int
    {
        return $this->maxRequests;
    }

    public function wasRetiredDueToCleanupFailure(): bool
    {
        return $this->retiredDueToCleanupFailure;
    }

    public function lastCleanupError(): ?Throwable
    {
        return $this->lastCleanupError;
    }

    /**
     * @return Closure(Closure(): void): bool
     */
    private function resolveLoopRunner(): Closure
    {
        if ($this->loopRunner !== null) {
            return $this->loopRunner;
        }

        if (! function_exists('frankenphp_handle_request')) {
            throw new RuntimeException(
                'FrankenPHP Worker Mode requires the FrankenPHP SAPI (frankenphp_handle_request() is not available).',
            );
        }

        return static function (Closure $handler): bool {
            /** @var callable(Closure): bool $fn */
            $fn = 'frankenphp_handle_request';

            return $fn($handler);
        };
    }
}
