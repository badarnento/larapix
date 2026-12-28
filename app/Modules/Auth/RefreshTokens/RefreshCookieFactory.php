<?php

declare(strict_types=1);

namespace App\Modules\Auth\RefreshTokens;

use Larapix\Core\Application\ConfigurationException;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Manages configurable refresh-token transport (`cookie` | `body` | `both`)
 * and builds hardened HttpOnly cookies for browser SPA clients.
 */
final readonly class RefreshCookieFactory
{
    public const TRANSPORT_COOKIE = 'cookie';

    public const TRANSPORT_BODY = 'body';

    public const TRANSPORT_BOTH = 'both';

    private string $transport;

    private string $sameSite;

    public function __construct(
        string $transport = self::TRANSPORT_COOKIE,
        private string $name = 'larapix_rt',
        private string $path = '/api/v1/auth',
        private ?string $domain = null,
        private bool $secure = false,
        string $sameSite = 'Lax',
    ) {
        $normalizedTransport = strtolower(trim($transport));

        if (! in_array($normalizedTransport, [self::TRANSPORT_COOKIE, self::TRANSPORT_BODY, self::TRANSPORT_BOTH], true)) {
            throw new ConfigurationException(sprintf(
                'Invalid AUTH_REFRESH_TRANSPORT "%s". Allowed values: cookie, body, both.',
                $transport,
            ));
        }

        $this->transport = $normalizedTransport;

        $normalizedSameSite = strtolower(trim($sameSite));

        $this->sameSite = match ($normalizedSameSite) {
            'strict' => Cookie::SAMESITE_STRICT,
            'none' => Cookie::SAMESITE_NONE,
            'lax' => Cookie::SAMESITE_LAX,
            default => throw new ConfigurationException('AUTH_REFRESH_COOKIE_SAMESITE must be Strict, Lax or None.'),
        };
        if ($this->usesCookie() && $this->sameSite === Cookie::SAMESITE_NONE && ! $this->secure) {
            throw new ConfigurationException('SameSite=None requires AUTH_REFRESH_COOKIE_SECURE=true and HTTPS.');
        }
    }

    public function transport(): string
    {
        return $this->transport;
    }

    public function usesCookie(): bool
    {
        return $this->transport === self::TRANSPORT_COOKIE || $this->transport === self::TRANSPORT_BOTH;
    }

    public function usesBody(): bool
    {
        return $this->transport === self::TRANSPORT_BODY || $this->transport === self::TRANSPORT_BOTH;
    }

    public function cookieName(): string
    {
        return $this->name;
    }

    public function makeCookie(string $plainToken, int $ttlSeconds): Cookie
    {
        return Cookie::create(
            name: $this->name,
            value: $plainToken,
            expire: time() + max(60, $ttlSeconds),
            path: $this->path,
            domain: $this->domain !== null && trim($this->domain) !== '' ? trim($this->domain) : null,
            secure: $this->secure,
            httpOnly: true,
            raw: false,
            sameSite: $this->sameSite,
        );
    }

    public function makeExpiredCookie(): Cookie
    {
        return Cookie::create(
            name: $this->name,
            value: '',
            expire: 1,
            path: $this->path,
            domain: $this->domain !== null && trim($this->domain) !== '' ? trim($this->domain) : null,
            secure: $this->secure,
            httpOnly: true,
            raw: false,
            sameSite: $this->sameSite,
        );
    }
}
