<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\Uuid;
use Throwable;

/**
 * Pure-PHP JWT issuer and verifier powered by firebase/php-jwt.
 * Fails closed when JWT_SECRET is missing or shorter than 32 bytes,
 * enforces exp, iat, iss, optional aud, and binds optional UUID sid for stateful sessions.
 */
final class FirebaseJwtTokenService implements TokenIssuerInterface
{
    /**
     * RFC 7518 §3.2 minimum HMAC key lengths in bytes per algorithm.
     *
     * @var array<string, int>
     */
    private const ALGORITHM_MIN_SECRET_LENGTHS = [
        'HS256' => 32,
        'HS384' => 48,
        'HS512' => 64,
    ];

    public function __construct(
        private readonly ?string $secret,
        private readonly string $algorithm = 'HS256',
        private readonly int $ttlSeconds = 900,
        private readonly string $issuer = 'larapix',
        private readonly int $leeway = 0,
        private readonly ?string $audience = null,
    ) {}

    /**
     * Validates configured algorithm and (when present or required) minimum HMAC key length.
     */
    public function validateConfiguration(bool $requireSecret = true): void
    {
        $this->requireValidAlgorithm();

        if ($requireSecret || ($this->secret !== null && $this->secret !== '')) {
            $this->requireValidSecret();
        }
    }

    public function issue(AuthIdentity $identity, ?string $sessionId = null): IssuedToken
    {
        $secret = $this->requireValidSecret();
        $algorithm = $this->requireValidAlgorithm();
        $now = time();
        $ttl = max(60, $this->ttlSeconds);

        $payload = [
            'iss' => $this->issuer,
            'sub' => (string) $identity->id,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttl,
            'jti' => Uuid::generate(),
            'email' => $identity->email,
            'name' => $identity->name,
            'roles' => $identity->roles,
            'permissions' => $identity->permissions,
        ];

        if ($sessionId !== null && trim($sessionId) !== '') {
            $payload['sid'] = trim($sessionId);
        }

        if ($this->audience !== null && trim($this->audience) !== '') {
            $payload['aud'] = trim($this->audience);
        }

        $token = JWT::encode($payload, $secret, $algorithm);

        return new IssuedToken(
            accessToken: $token,
            tokenType: 'Bearer',
            expiresIn: $ttl,
            sessionId: $sessionId !== null && trim($sessionId) !== '' ? trim($sessionId) : null,
        );
    }

    public function verify(string $token): AuthIdentity
    {
        $secret = $this->requireValidSecret();
        $algorithm = $this->requireValidAlgorithm();

        if (trim($token) === '') {
            throw InvalidTokenException::malformed('Token must not be empty.');
        }

        $previousLeeway = JWT::$leeway;
        JWT::$leeway = max(0, $this->leeway);

        try {
            $decoded = (array) JWT::decode($token, new Key($secret, $algorithm));
        } catch (ExpiredException $exception) {
            throw InvalidTokenException::expired($exception);
        } catch (Throwable $exception) {
            throw InvalidTokenException::malformed('Invalid authentication token.', $exception);
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        $exp = $decoded['exp'] ?? null;

        if (! is_int($exp)) {
            throw InvalidTokenException::malformed('Token is missing a valid expiration (exp) claim.');
        }

        $iat = $decoded['iat'] ?? null;

        if ($iat !== null && (! is_int($iat) || $exp <= $iat)) {
            throw InvalidTokenException::malformed('Token has an invalid issued-at (iat) or expiration (exp) claim.');
        }

        $iss = $this->validateIssuerAndAudience($decoded);

        $sid = $decoded['sid'] ?? null;

        if ($sid !== null && (! is_string($sid) || ! Uuid::isValid($sid))) {
            throw InvalidTokenException::malformed('Token session identifier (sid) is invalid.');
        }

        $subject = $decoded['sub'] ?? null;
        $email = $decoded['email'] ?? null;
        $name = $decoded['name'] ?? null;

        if ((! is_string($subject) && ! is_int($subject)) || ! is_string($email) || ! is_string($name)) {
            throw InvalidTokenException::malformed('Token is missing required identity claims.');
        }

        $id = is_string($subject) && ctype_digit($subject) ? (int) $subject : $subject;

        return new AuthIdentity(
            id: $id,
            email: $email,
            name: $name,
            roles: $this->extractStringList($decoded['roles'] ?? null),
            permissions: $this->extractStringList($decoded['permissions'] ?? null),
            claims: [
                'jti' => is_string($decoded['jti'] ?? null) ? $decoded['jti'] : null,
                'iss' => $iss,
                'aud' => is_string($decoded['aud'] ?? null) || is_array($decoded['aud'] ?? null) ? $decoded['aud'] : null,
                'sid' => $sid,
            ],
        );
    }

    public function decodeSessionIgnoringExpiry(string $token): ?array
    {
        $trimmed = trim($token);

        if ($trimmed === '') {
            return null;
        }

        try {
            $secret = $this->requireValidSecret();
            $algorithm = $this->requireValidAlgorithm();
        } catch (ConfigurationException) {
            return null;
        }

        $parts = explode('.', $trimmed);

        if (count($parts) !== 3) {
            return null;
        }

        // Read unverified exp solely to evaluate signature with a timestamp prior to exp;
        // cryptographic signature, algorithm, iss, aud, and sid are still verified by JWT::decode().
        $rawPayload = json_decode(JWT::urlsafeB64Decode($parts[1]), true);

        if (! is_array($rawPayload) || ! is_int($rawPayload['exp'] ?? null)) {
            return null;
        }

        $unverifiedExp = $rawPayload['exp'];
        $unverifiedIat = $rawPayload['iat'] ?? null;

        if ($unverifiedIat !== null && (! is_int($unverifiedIat) || $unverifiedExp <= $unverifiedIat)) {
            return null;
        }

        $previousLeeway = JWT::$leeway;
        $previousTimestamp = JWT::$timestamp;
        JWT::$leeway = max(0, $this->leeway);

        if ($unverifiedExp <= time()) {
            JWT::$timestamp = $unverifiedExp - 1;
        }

        try {
            $decoded = (array) JWT::decode($trimmed, new Key($secret, $algorithm));
            $this->validateIssuerAndAudience($decoded);
        } catch (Throwable) {
            return null;
        } finally {
            JWT::$leeway = $previousLeeway;
            JWT::$timestamp = $previousTimestamp;
        }

        $subject = $decoded['sub'] ?? null;
        $sid = $decoded['sid'] ?? null;

        if ((! is_string($subject) && ! is_int($subject)) || ! is_string($sid) || ! Uuid::isValid($sid)) {
            return null;
        }

        $userId = is_string($subject) && ctype_digit($subject) ? (int) $subject : $subject;

        return [
            'user_id' => $userId,
            'session_id' => $sid,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $decoded
     */
    private function validateIssuerAndAudience(array $decoded): string
    {
        $iss = $decoded['iss'] ?? null;

        if (! is_string($iss) || $iss !== $this->issuer) {
            throw InvalidTokenException::malformed('Token issuer (iss) does not match.');
        }

        if ($this->audience !== null && trim($this->audience) !== '') {
            $expectedAudience = trim($this->audience);
            $aud = $decoded['aud'] ?? null;
            $matchesAudience = (is_string($aud) && $aud === $expectedAudience)
                || (is_array($aud) && in_array($expectedAudience, $aud, true));

            if (! $matchesAudience) {
                throw InvalidTokenException::malformed('Token audience (aud) does not match.');
            }
        }

        return $iss;
    }

    /**
     * @return list<string>
     */
    private function extractStringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $items[] = $item;
            }
        }

        return array_values(array_unique($items));
    }

    private function requireValidSecret(): string
    {
        $algorithm = $this->requireValidAlgorithm();
        $minLength = self::ALGORITHM_MIN_SECRET_LENGTHS[$algorithm];

        if ($this->secret === null || strlen($this->secret) < $minLength) {
            throw new ConfigurationException(sprintf(
                'JWT_SECRET must be configured and at least %d characters (bytes) long for %s.',
                $minLength,
                $algorithm,
            ));
        }

        return $this->secret;
    }

    private function requireValidAlgorithm(): string
    {
        if (! array_key_exists($this->algorithm, self::ALGORITHM_MIN_SECRET_LENGTHS)) {
            throw new ConfigurationException(sprintf(
                'Unsupported JWT algorithm "%s". Allowed algorithms: %s.',
                $this->algorithm,
                implode(', ', array_keys(self::ALGORITHM_MIN_SECRET_LENGTHS)),
            ));
        }

        return $this->algorithm;
    }
}
