<?php

declare(strict_types=1);

namespace Larapix\Core\Http\Middleware;

use Closure;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header-only, constant-time API key authentication middleware.
 * Never accepts API keys from query strings or request bodies.
 */
final class ApiKeyMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ConfigInterface $config,
        private readonly RequestContext $context,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $headerName = $this->config->string('http.api_key.header', 'X-API-Key');
        $providedKey = $request->headers->get($headerName);

        if (! is_string($providedKey) || $providedKey === '') {
            return ApiResponse::unauthorized('Missing API key', $this->context->requestId());
        }

        $validKeys = $this->validKeys();

        if ($validKeys === []) {
            return ApiResponse::unauthorized('Invalid API key', $this->context->requestId());
        }

        $matched = false;

        foreach ($validKeys as $validKey) {
            if (hash_equals($validKey, $providedKey)) {
                $matched = true;
            }
        }

        if (! $matched) {
            return ApiResponse::unauthorized('Invalid API key', $this->context->requestId());
        }

        return $next($request);
    }

    /**
     * @return list<string>
     */
    private function validKeys(): array
    {
        $raw = $this->config->get('http.api_key.keys', []);

        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }

        if (! is_array($raw)) {
            return [];
        }

        $keys = [];

        foreach ($raw as $key) {
            if (! is_string($key)) {
                continue;
            }

            $trimmed = trim($key);

            if ($trimmed !== '') {
                $keys[] = $trimmed;
            }
        }

        return $keys;
    }
}
