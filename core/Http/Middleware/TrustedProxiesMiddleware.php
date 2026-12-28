<?php

declare(strict_types=1);

namespace Larapix\Core\Http\Middleware;

use Closure;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\Env;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Http\Request;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Configures Symfony process-level trusted proxy settings once during HTTP bootstrap.
 *
 * Defaults strictly to X-Forwarded-For, X-Forwarded-Proto, and X-Forwarded-Port
 * (never trusting X-Forwarded-Host or X-Forwarded-Prefix unless explicitly opted in).
 */
final class TrustedProxiesMiddleware implements MiddlewareInterface
{
    public const DEFAULT_HEADERS = SymfonyRequest::HEADER_X_FORWARDED_FOR
        | SymfonyRequest::HEADER_X_FORWARDED_PROTO
        | SymfonyRequest::HEADER_X_FORWARDED_PORT;

    /** @var array<string, int> */
    private const HEADER_MAP = [
        'for' => SymfonyRequest::HEADER_X_FORWARDED_FOR,
        'host' => SymfonyRequest::HEADER_X_FORWARDED_HOST,
        'proto' => SymfonyRequest::HEADER_X_FORWARDED_PROTO,
        'port' => SymfonyRequest::HEADER_X_FORWARDED_PORT,
        'prefix' => SymfonyRequest::HEADER_X_FORWARDED_PREFIX,
    ];

    public function __construct(
        private readonly ConfigInterface $config,
    ) {}

    /**
     * Initializes Symfony's process-wide trusted proxy list once during application bootstrap.
     */
    public static function configureFromConfig(ConfigInterface $config): void
    {
        $rawProxies = $config->get('http.trusted_proxies.proxies', []);
        $proxies = self::parseProxies($rawProxies);
        $headers = self::parseHeaders($config->get('http.trusted_proxies.headers'));

        if ($proxies === []) {
            SymfonyRequest::setTrustedProxies([], $headers);

            return;
        }

        $isStrictEnv = ! Env::isDevelopmentEnvironment($config->string('app.env', 'production'));
        $containsWildcard = in_array('*', $proxies, true);

        if ($containsWildcard) {
            if (count($proxies) > 1) {
                throw new ConfigurationException(
                    'TRUSTED_PROXIES must not mix wildcard "*" with explicit proxy IP/CIDR entries.',
                );
            }

            if ($isStrictEnv) {
                throw new ConfigurationException(
                    'Wildcard TRUSTED_PROXIES="*" is forbidden outside local/testing environments. Configure explicit proxy IPs or CIDRs.',
                );
            }

            // Symfony natively resolves the REMOTE_ADDR sentinel per request without mutating static state
            SymfonyRequest::setTrustedProxies(['REMOTE_ADDR'], $headers);

            return;
        }

        if ($isStrictEnv) {
            foreach ($proxies as $proxy) {
                if (! self::isValidIpOrCidr($proxy)) {
                    throw new ConfigurationException(sprintf(
                        'Invalid TRUSTED_PROXIES entry "%s" outside local/testing environments. Only explicit IPv4/IPv6 addresses or CIDR blocks are allowed (sentinels like REMOTE_ADDR are forbidden).',
                        $proxy,
                    ));
                }
            }
        }

        SymfonyRequest::setTrustedProxies($proxies, $headers);
    }

    public function handle(Request $request, Closure $next): Response
    {
        self::configureFromConfig($this->config);

        return $next($request);
    }

    /**
     * @return list<string>
     */
    private static function parseProxies(mixed $raw): array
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

        return array_values(array_unique($result));
    }

    private static function isValidIpOrCidr(string $entry): bool
    {
        if (! str_contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        $parts = explode('/', $entry);

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '' || ! ctype_digit($parts[1])) {
            return false;
        }

        [$ip, $prefix] = $parts;
        $prefixInt = (int) $prefix;

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $prefixInt >= 0 && $prefixInt <= 32;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $prefixInt >= 0 && $prefixInt <= 128;
        }

        return false;
    }

    /**
     * @return int<0, 63>
     */
    private static function parseHeaders(mixed $raw): int
    {
        if ($raw === null || $raw === '') {
            return self::DEFAULT_HEADERS;
        }

        if (is_int($raw)) {
            return $raw & 63;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);

            if ($trimmed === '') {
                return self::DEFAULT_HEADERS;
            }

            if (ctype_digit($trimmed)) {
                return ((int) $trimmed) & 63;
            }

            $mask = 0;

            foreach (explode(',', strtolower($trimmed)) as $token) {
                $name = trim($token);

                if ($name === '') {
                    continue;
                }

                if (! array_key_exists($name, self::HEADER_MAP)) {
                    throw new ConfigurationException(sprintf(
                        'Unsupported trusted proxy header "%s". Allowed: %s.',
                        $name,
                        implode(', ', array_keys(self::HEADER_MAP)),
                    ));
                }

                $mask |= self::HEADER_MAP[$name];
            }

            return $mask > 0 ? ($mask & 63) : self::DEFAULT_HEADERS;
        }

        return self::DEFAULT_HEADERS;
    }
}
