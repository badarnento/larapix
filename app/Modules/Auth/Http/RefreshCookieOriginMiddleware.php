<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use App\Modules\Auth\RefreshTokens\RefreshCookieFactory;
use Closure;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Http\HttpException;
use Larapix\Core\Http\Middleware\MiddlewareInterface;
use Larapix\Core\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class RefreshCookieOriginMiddleware implements MiddlewareInterface
{
    public function __construct(private RefreshCookieFactory $cookies, private ConfigInterface $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->cookies->usesCookie() || ! $request->cookies->has($this->cookies->cookieName())) {
            return $next($request);
        }

        $this->assertTrustedOrigin($request);

        return $next($request);
    }

    public function assertTrustedOrigin(Request $request): void
    {
        $rawOrigin = $request->headers->get('Origin');
        $origin = $rawOrigin !== null
            ? $this->strictOriginOf($rawOrigin)
            : $this->originOf($request->headers->get('Referer'));

        if ($origin === null || ! $this->isTrusted($origin)) {
            throw new HttpException(403, 'Refresh cookie requires a trusted Origin or Referer.');
        }
    }

    private function isTrusted(string $origin): bool
    {
        if ($origin === $this->originOf($this->config->string('app.url'))) {
            return true;
        }

        if (! $this->config->bool('http.cors.enabled', true)
            || ! $this->config->bool('http.cors.supports_credentials', false)) {
            return false;
        }

        $allowed = $this->config->get('http.cors.allowed_origins', []);
        $allowed = is_string($allowed) ? array_map('trim', explode(',', $allowed)) : $allowed;

        if (! is_array($allowed)) {
            return false;
        }

        $trustedOrigins = [];
        foreach ($allowed as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $trimmed = trim($entry);
            if ($trimmed === '*') {
                return false;
            }

            $normalized = $this->strictOriginOf($trimmed);
            if ($normalized !== null) {
                $trustedOrigins[] = $normalized;
            }
        }

        return in_array($origin, $trustedOrigins, true);
    }

    private function strictOriginOf(string $origin): ?string
    {
        $normalized = $this->originOf($origin);

        return $normalized !== null && strtolower($origin) === $normalized ? $normalized : null;
    }

    private function originOf(?string $url): ?string
    {
        if ($url === null || ! preg_match('~^(https?://[a-z0-9.\\-\\[\\]:]+)(?:[/?#]|$)~iD', $url, $matches)) {
            return null;
        }

        return strtolower($matches[1]);
    }
}
