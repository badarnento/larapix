<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use DateInterval;
use DateTimeImmutable;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\Uuid;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Hmac\Sha384;
use Lcobucci\JWT\Signer\Hmac\Sha512;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\RegisteredClaims;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Pure-PHP JWT issuer and verifier powered by lcobucci/jwt.
 * Uses immutable, stateless configuration (worker-safe for FrankenPHP),
 * fails closed when JWT_SECRET is missing or shorter than RFC 7518 minimums,
 * enforces exp, iat, iss, optional aud, and binds optional UUID sid for stateful sessions.
 */
final class LcobucciJwtTokenService implements TokenIssuerInterface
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

    private readonly ClockInterface $clock;

    public function __construct(
        private readonly ?string $secret,
        private readonly string $algorithm = 'HS256',
        private readonly int $ttlSeconds = 900,
        private readonly string $issuer = 'larapix',
        private readonly int $leeway = 0,
        private readonly ?string $audience = null,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new readonly class implements ClockInterface
        {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('now');
            }
        };
    }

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
        $config = $this->createConfiguration();
        $issuer = $this->requireValidIssuer();
        $subject = (string) $identity->id;

        if ($subject === '') {
            throw new ConfigurationException('JWT subject (sub) must not be empty.');
        }

        $now = $this->clock->now();
        $ttl = max(60, $this->ttlSeconds);
        $jti = Uuid::generate();

        if ($jti === '') {
            throw new ConfigurationException('Generated JWT ID (jti) must not be empty.');
        }

        $builder = $config->builder(ChainedFormatter::withUnixTimestampDates())
            ->issuedBy($issuer)
            ->relatedTo($subject)
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($now->modify(sprintf('+%d seconds', $ttl)))
            ->identifiedBy($jti)
            ->withClaim('email', $identity->email)
            ->withClaim('name', $identity->name)
            ->withClaim('roles', $identity->roles)
            ->withClaim('permissions', $identity->permissions);

        $normalizedSessionId = $sessionId !== null && trim($sessionId) !== '' ? trim($sessionId) : null;

        if ($normalizedSessionId !== null) {
            $builder = $builder->withClaim('sid', $normalizedSessionId);
        }

        $normalizedAudience = $this->normalizedAudience();

        if ($normalizedAudience !== null) {
            $builder = $builder->permittedFor($normalizedAudience);
        }

        $token = $builder->getToken($config->signer(), $config->signingKey());

        return new IssuedToken(
            accessToken: $token->toString(),
            tokenType: 'Bearer',
            expiresIn: $ttl,
            sessionId: $normalizedSessionId,
        );
    }

    public function verify(string $token): AuthIdentity
    {
        $config = $this->createConfiguration();
        $trimmed = trim($token);

        if ($trimmed === '') {
            throw InvalidTokenException::malformed('Token must not be empty.');
        }

        try {
            $parsed = $config->parser()->parse($trimmed);
        } catch (Throwable $exception) {
            throw InvalidTokenException::malformed('Invalid authentication token.', $exception);
        }

        if (! $parsed instanceof UnencryptedToken) {
            throw InvalidTokenException::malformed('Invalid authentication token.');
        }

        $validator = $config->validator();

        try {
            $validator->assert(
                $parsed,
                new SignedWith($config->signer(), $config->verificationKey()),
            );
        } catch (Throwable $exception) {
            throw InvalidTokenException::malformed('Invalid authentication token.', $exception);
        }

        $claims = $parsed->claims();
        $exp = $claims->get(RegisteredClaims::EXPIRATION_TIME);

        if (! $exp instanceof DateTimeImmutable) {
            throw InvalidTokenException::malformed('Token is missing a valid expiration (exp) claim.');
        }

        $iat = $claims->get(RegisteredClaims::ISSUED_AT);

        if (! $iat instanceof DateTimeImmutable || $exp <= $iat) {
            throw InvalidTokenException::malformed('Token is missing a valid issued-at (iat) or expiration (exp) claim.');
        }

        $leewayInterval = new DateInterval('PT' . max(0, $this->leeway) . 'S');

        try {
            $validator->assert($parsed, new LooseValidAt($this->clock, $leewayInterval));
        } catch (Throwable $exception) {
            if ($parsed->isExpired($this->clock->now()->sub($leewayInterval))) {
                throw InvalidTokenException::expired($exception);
            }

            throw InvalidTokenException::malformed('Invalid authentication token.', $exception);
        }

        $iss = $this->validateIssuerAndAudience($config, $parsed);

        $sid = $claims->get('sid');

        if ($sid !== null && (! is_string($sid) || ! Uuid::isValid($sid))) {
            throw InvalidTokenException::malformed('Token session identifier (sid) is invalid.');
        }

        $subject = $claims->get(RegisteredClaims::SUBJECT);
        $email = $claims->get('email');
        $name = $claims->get('name');

        if ((! is_string($subject) && ! is_int($subject)) || ! is_string($email) || ! is_string($name)) {
            throw InvalidTokenException::malformed('Token is missing required identity claims.');
        }

        $id = is_string($subject) && ctype_digit($subject) ? (int) $subject : $subject;
        $jti = $claims->get(RegisteredClaims::ID);

        return new AuthIdentity(
            id: $id,
            email: $email,
            name: $name,
            roles: $this->extractStringList($claims->get('roles')),
            permissions: $this->extractStringList($claims->get('permissions')),
            claims: [
                'jti' => is_string($jti) ? $jti : null,
                'iss' => $iss,
                'aud' => $this->normalizeAudienceClaim($claims->get(RegisteredClaims::AUDIENCE)),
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
            $config = $this->createConfiguration();
            $parsed = $config->parser()->parse($trimmed);
        } catch (Throwable) {
            return null;
        }

        if (! $parsed instanceof UnencryptedToken) {
            return null;
        }

        $validator = $config->validator();

        if (! $validator->validate($parsed, new SignedWith($config->signer(), $config->verificationKey()))) {
            return null;
        }

        try {
            $this->validateIssuerAndAudience($config, $parsed);
        } catch (Throwable) {
            return null;
        }

        $claims = $parsed->claims();
        $exp = $claims->get(RegisteredClaims::EXPIRATION_TIME);
        $iat = $claims->get(RegisteredClaims::ISSUED_AT);

        if (! $exp instanceof DateTimeImmutable || ! $iat instanceof DateTimeImmutable || $exp <= $iat) {
            return null;
        }

        $subject = $claims->get(RegisteredClaims::SUBJECT);
        $sid = $claims->get('sid');

        if ((! is_string($subject) && ! is_int($subject)) || ! is_string($sid) || ! Uuid::isValid($sid)) {
            return null;
        }

        $userId = is_string($subject) && ctype_digit($subject) ? (int) $subject : $subject;

        return [
            'user_id' => $userId,
            'session_id' => $sid,
        ];
    }

    private function createConfiguration(): Configuration
    {
        $secret = $this->requireValidSecret();
        $signer = $this->requireValidSigner();

        return Configuration::forSymmetricSigner($signer, InMemory::plainText($secret));
    }

    private function validateIssuerAndAudience(Configuration $config, UnencryptedToken $token): string
    {
        $issuer = $this->requireValidIssuer();
        $validator = $config->validator();

        if (! $validator->validate($token, new IssuedBy($issuer))) {
            throw InvalidTokenException::malformed('Token issuer (iss) does not match.');
        }

        $expectedAudience = $this->normalizedAudience();

        if ($expectedAudience !== null && ! $validator->validate($token, new PermittedFor($expectedAudience))) {
            throw InvalidTokenException::malformed('Token audience (aud) does not match.');
        }

        return $issuer;
    }

    /**
     * @return string|array<array-key, mixed>|null
     */
    private function normalizeAudienceClaim(mixed $aud): string|array|null
    {
        if (is_string($aud)) {
            return $aud;
        }

        if (! is_array($aud) || $aud === []) {
            return null;
        }

        if (count($aud) === 1 && isset($aud[0]) && is_string($aud[0])) {
            return $aud[0];
        }

        return $aud;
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

    /**
     * @return non-empty-string
     */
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

    /**
     * @return non-empty-string
     */
    private function requireValidIssuer(): string
    {
        if ($this->issuer === '') {
            throw new ConfigurationException('JWT_ISSUER must not be empty.');
        }

        return $this->issuer;
    }

    /**
     * @return non-empty-string|null
     */
    private function normalizedAudience(): ?string
    {
        if ($this->audience === null) {
            return null;
        }

        $trimmed = trim($this->audience);

        return $trimmed !== '' ? $trimmed : null;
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

    private function requireValidSigner(): Signer
    {
        return match ($this->requireValidAlgorithm()) {
            'HS256' => new Sha256(),
            'HS384' => new Sha384(),
            'HS512' => new Sha512(),
            default => throw new ConfigurationException(sprintf('Unsupported JWT algorithm "%s".', $this->algorithm)),
        };
    }
}
