<?php

declare(strict_types=1);

namespace Larapix\Core\Http\Middleware;

use Closure;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Contracts\RateLimiterStoreInterface;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Symfony\Component\HttpFoundation\Response;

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
    ): Response {
        $limit = $maxAttempts !== null && is_numeric($maxAttempts)
            ? max(1, (int) $maxAttempts)
            : max(1, $this->config->int('http.rate_limit.max_attempts', 60));

        $decay = $decaySeconds !== null && is_numeric($decaySeconds)
            ? max(1, (int) $decaySeconds)
            : max(1, $this->config->int('http.rate_limit.decay_seconds', 60));

        $key = $this->resolveKey($request);
        $state = $this->store->hit($key, $decay);

        $remaining = max(0, $limit - $state['attempts']);
        $retryAfter = max(1, $state['reset_at'] - time());

        if ($state['attempts'] > $limit) {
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

    private function resolveKey(Request $request): string
    {
        $clientIp = $request->ip() ?? 'unknown';
        $subject = $this->context->user() !== null
            ? 'user:' . $this->context->user()->getAuthIdentifier()
            : 'ip:' . $clientIp;

        return hash('sha256', $subject . '|' . $request->getMethod() . '|' . $request->getPathInfo());
    }
}
