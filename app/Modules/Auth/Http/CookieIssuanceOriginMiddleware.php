<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use App\Modules\Auth\RefreshTokens\RefreshCookieFactory;
use Closure;
use Larapix\Core\Http\Middleware\MiddlewareInterface;
use Larapix\Core\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prevents cross-site login CSRF on endpoints that mint HttpOnly refresh cookies
 * (`/login`, `/verify-otp`), even on first-time requests carrying no cookie yet.
 *
 * - `body` transport: skipped (native API clients).
 * - `cookie` transport: always requires a trusted Origin or Referer.
 * - `both` transport: requires a trusted Origin or Referer whenever any browser
 *   origin/fetch/cookie header is present while still permitting headerless native clients.
 */
final readonly class CookieIssuanceOriginMiddleware implements MiddlewareInterface
{
    public function __construct(
        private RefreshCookieFactory $cookies,
        private RefreshCookieOriginMiddleware $originGuard,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->cookies->usesCookie()) {
            return $next($request);
        }

        $isBrowserRequest = $request->headers->has('Origin')
            || $request->headers->has('Referer')
            || $request->headers->has('Sec-Fetch-Site')
            || $request->cookies->has($this->cookies->cookieName());

        if (! $this->cookies->usesBody() || $isBrowserRequest) {
            $this->originGuard->assertTrustedOrigin($request);
        }

        return $next($request);
    }
}
