<?php

declare(strict_types=1);

namespace Larapix\Core\Runtime;

use Larapix\Core\Http\HttpKernel;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\ResponseEmitter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared single-request HTTP runtime serving Built-in Server ('builtin'),
 * FrankenPHP Classic ('frankenphp:classic'), and PHP-FPM + Nginx ('fpm').
 */
final class SingleRequestRuntime implements HttpRuntimeInterface
{
    public function __construct(
        private readonly HttpKernel $kernel,
        private readonly ResponseEmitter $emitter,
        private readonly string $name = 'builtin',
    ) {}

    public function name(): string
    {
        return $this->name;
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
        $request = Request::capture();
        $response = null;

        try {
            $response = $this->kernel->handle($request);
            $this->emitter->emit($response);
        } finally {
            $this->kernel->terminate($request, $response);
        }

        return 0;
    }

    public function isPersistent(): bool
    {
        return false;
    }
}
