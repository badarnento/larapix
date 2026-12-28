<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Closure;
use Larapix\Core\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequestProbeMiddleware
{
    private int $calls = 0;

    public function __construct(private readonly Request $injected) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Probe', $this->injected->bearerToken() . '/' . ++$this->calls);

        return $response;
    }
}
