<?php

declare(strict_types=1);

namespace Larapix\Core\Http\Middleware;

use Closure;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ConfigInterface $config,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $this->config->bool('http.security_headers.enabled', true)) {
            return $response;
        }

        $headers = $this->config->array('http.security_headers.headers', []);

        foreach ($headers as $name => $value) {
            if (! is_string($name) || ! is_string($value) || $value === '') {
                continue;
            }

            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        $response->headers->remove('X-Powered-By');

        return $response;
    }
}
