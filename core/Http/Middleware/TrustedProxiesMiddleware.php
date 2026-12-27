<?php

declare(strict_types=1);

namespace Larapix\Core\Http\Middleware;

use Closure;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Http\Request;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;

final class TrustedProxiesMiddleware implements MiddlewareInterface
{
    private const DEFAULT_HEADERS = SymfonyRequest::HEADER_X_FORWARDED_FOR
        | SymfonyRequest::HEADER_X_FORWARDED_HOST
        | SymfonyRequest::HEADER_X_FORWARDED_PORT
        | SymfonyRequest::HEADER_X_FORWARDED_PROTO
        | SymfonyRequest::HEADER_X_FORWARDED_PREFIX;

    public function __construct(
        private readonly ConfigInterface $config,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $rawProxies = $this->config->get('http.trusted_proxies.proxies', []);
        $proxies = $this->parseProxies($rawProxies);

        if ($proxies === []) {
            SymfonyRequest::setTrustedProxies([], self::DEFAULT_HEADERS);

            return $next($request);
        }

        $headers = $this->config->int('http.trusted_proxies.headers', self::DEFAULT_HEADERS) & 63;
        $resolved = $proxies === ['*']
            ? [$request->server->get('REMOTE_ADDR', '127.0.0.1')]
            : $proxies;

        /** @var list<string> $resolvedStrings */
        $resolvedStrings = array_values(array_filter($resolved, static fn(mixed $ip): bool => is_string($ip) && $ip !== ''));

        SymfonyRequest::setTrustedProxies($resolvedStrings, $headers);

        return $next($request);
    }

    /**
     * @return list<string>
     */
    private function parseProxies(mixed $raw): array
    {
        if (is_string($raw)) {
            $items = explode(',', $raw);
        } elseif (is_array($raw)) {
            $items = $raw;
        } else {
            return [];
        }

        $result = [];

        foreach ($items as $item) {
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
