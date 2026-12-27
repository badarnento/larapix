<?php

declare(strict_types=1);

namespace Larapix\Core\Http\Middleware;

use Closure;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CorsMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ConfigInterface $config,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->config->bool('http.cors.enabled', true)) {
            return $next($request);
        }

        $origin = $request->headers->get('Origin');
        $isPreflight = $request->getMethod() === 'OPTIONS'
            && is_string($origin)
            && $origin !== ''
            && $request->headers->has('Access-Control-Request-Method');

        if ($isPreflight) {
            $response = new Response('', Response::HTTP_NO_CONTENT);
            $this->applyCorsHeaders($response, $origin, true);

            return $response;
        }

        $response = $next($request);

        if (is_string($origin) && $origin !== '') {
            $this->applyCorsHeaders($response, $origin, false);
        }

        return $response;
    }

    private function applyCorsHeaders(Response $response, string $origin, bool $isPreflight): void
    {
        $allowedOrigins = $this->stringList($this->config->get('http.cors.allowed_origins', ['*']));
        $supportsCredentials = $this->config->bool('http.cors.supports_credentials', false);

        $matchedOrigin = $this->matchOrigin($origin, $allowedOrigins, $supportsCredentials);

        if ($matchedOrigin === null) {
            return;
        }

        $response->headers->set('Access-Control-Allow-Origin', $matchedOrigin);

        if ($matchedOrigin !== '*') {
            $response->headers->set('Vary', 'Origin', false);
        }

        if ($supportsCredentials) {
            $response->headers->set('Access-Control-Allow-Credentials', 'true');
        }

        $exposedHeaders = $this->stringList($this->config->get('http.cors.exposed_headers', ['X-Request-Id']));

        if ($exposedHeaders !== []) {
            $response->headers->set('Access-Control-Expose-Headers', implode(', ', $exposedHeaders));
        }

        if (! $isPreflight) {
            return;
        }

        $allowedMethods = $this->stringList($this->config->get('http.cors.allowed_methods', ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS']));
        $allowedHeaders = $this->stringList($this->config->get('http.cors.allowed_headers', ['Content-Type', 'Authorization', 'X-Requested-With', 'X-Request-Id', 'X-API-Key']));
        $maxAge = $this->config->int('http.cors.max_age', 600);

        $response->headers->set('Access-Control-Allow-Methods', implode(', ', $allowedMethods));
        $response->headers->set('Access-Control-Allow-Headers', implode(', ', $allowedHeaders));

        if ($maxAge > 0) {
            $response->headers->set('Access-Control-Max-Age', (string) $maxAge);
        }
    }

    /**
     * @param  list<string>  $allowedOrigins
     */
    private function matchOrigin(string $origin, array $allowedOrigins, bool $supportsCredentials): ?string
    {
        if (in_array('*', $allowedOrigins, true)) {
            // Fail closed: wildcard origins cannot be paired with Access-Control-Allow-Credentials: true.
            return $supportsCredentials ? null : '*';
        }

        return in_array($origin, $allowedOrigins, true) ? $origin : null;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $item) {
            if (! is_string($item)) {
                continue;
            }

            $trimmed = trim($item);

            if ($trimmed !== '') {
                $result[] = $trimmed;
            }
        }

        return $result;
    }
}
