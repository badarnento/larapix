<?php

declare(strict_types=1);

namespace Larapix\Core\Http\Middleware;

use Closure;
use Illuminate\Routing\Route;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\RateLimiterStoreInterface;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\HttpException;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class RateLimitMiddleware
{
    public function __construct(
        private readonly RateLimiterStoreInterface $store,
        private readonly ConfigInterface $config,
        private readonly RequestContext $context,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(
        Request $request,
        Closure $next,
        ?string $maxAttempts = null,
        ?string $decaySeconds = null,
        ?string $accountField = null,
    ): Response {
        $limit = $maxAttempts !== null && is_numeric($maxAttempts)
            ? max(1, (int) $maxAttempts)
            : max(1, $this->config->int('http.rate_limit.max_attempts', 60));

        $decay = $decaySeconds !== null && is_numeric($decaySeconds)
            ? max(1, (int) $decaySeconds)
            : max(1, $this->config->int('http.rate_limit.decay_seconds', 60));

        $keys = $this->resolveKeys($request, $accountField);
        $worstAttempts = 0;
        $worstResetAt = time() + $decay;

        foreach ($keys as $key) {
            try {
                $state = $this->store->hit($key, $decay);
            } catch (Throwable $exception) {
                // Fail closed when the configured rate-limit backend is unavailable
                throw new HttpException(
                    statusCode: Response::HTTP_SERVICE_UNAVAILABLE,
                    message: 'Rate limit service unavailable.',
                    previous: $exception,
                );
            }

            if ($state['attempts'] > $worstAttempts) {
                $worstAttempts = $state['attempts'];
                $worstResetAt = $state['reset_at'];
            }
        }

        $remaining = max(0, $limit - $worstAttempts);
        $retryAfter = max(1, $worstResetAt - time());

        if ($worstAttempts > $limit) {
            return ApiResponse::error(
                message: 'Too many requests',
                status: Response::HTTP_TOO_MANY_REQUESTS,
                requestId: $this->context->requestId(),
                headers: [
                    'X-RateLimit-Limit' => (string) $limit,
                    'X-RateLimit-Remaining' => '0',
                    'Retry-After' => (string) $retryAfter,
                ],
            );
        }

        $response = $next($request);
        $response->headers->set('X-RateLimit-Limit', (string) $limit);
        $response->headers->set('X-RateLimit-Remaining', (string) $remaining);

        return $response;
    }

    /**
     * @return list<string>
     */
    private function resolveKeys(Request $request, ?string $accountField): array
    {
        $routeIdentity = $this->canonicalRouteIdentity($request);
        $clientIp = $request->ip() ?? 'unknown';
        $subject = $this->context->user() !== null
            ? 'user:' . $this->context->user()->getAuthIdentifier()
            : 'ip:' . $clientIp;

        $keys = [
            hash('sha256', $subject . '|' . $routeIdentity),
        ];

        if ($accountField !== null && trim($accountField) !== '' && $this->context->user() === null) {
            $accountValue = $this->extractAccountIdentifier($request, trim($accountField));

            if ($accountValue !== null) {
                $accountHash = hash('sha256', strtolower(trim($accountValue)));
                $keys[] = hash('sha256', 'acct:' . $accountHash . '|' . $routeIdentity);
            }
        }

        return $keys;
    }

    private function canonicalRouteIdentity(Request $request): string
    {
        $method = strtoupper($request->getMethod());
        $route = $request->route();

        if ($route instanceof Route) {
            $name = $route->getName();

            if (is_string($name) && $name !== '') {
                return $method . '|name:' . $name;
            }

            return $method . '|uri:' . ltrim($route->uri(), '/');
        }

        $path = rtrim($request->getPathInfo(), '/');

        return $method . '|path:' . ($path !== '' ? $path : '/');
    }

    private function extractAccountIdentifier(Request $request, string $field): ?string
    {
        $source = $request->isJson() ? $request->json()->all() : $request->request->all();
        $value = $source[$field] ?? null;

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return $value;
    }
}
