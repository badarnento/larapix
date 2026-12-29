<?php

declare(strict_types=1);

use App\Modules\Auth\AuthIdentity;
use App\Modules\Auth\InvalidTokenException;
use App\Modules\Auth\LcobucciJwtTokenService;
use Larapix\Core\Application\Uuid;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;

/**
 * Helper to sign arbitrary test JWTs with lcobucci/jwt (including malformed/missing registered claims).
 *
 * @param  non-empty-string  $secret
 */
function signTestJwt(string $secret, callable $configure): string
{
    $config = Configuration::forSymmetricSigner(new Sha256(), InMemory::plainText($secret));
    $builder = $configure($config->builder(ChainedFormatter::withUnixTimestampDates()));

    return $builder->getToken($config->signer(), $config->signingKey())->toString();
}

it('rejects JWTs missing an expiration (exp) claim even when validly signed', function (): void {
    $secret = str_repeat('a', 32);
    $service = new LcobucciJwtTokenService(secret: $secret, issuer: 'https://api.larapix.test');

    $tokenWithoutExp = signTestJwt($secret, static fn($b) => $b
        ->issuedBy('https://api.larapix.test')
        ->relatedTo('1')
        ->issuedAt(new DateTimeImmutable('now'))
        ->withClaim('email', 'alice@larapix.test')
        ->withClaim('name', 'Alice'));

    expect(static fn() => $service->verify($tokenWithoutExp))
        ->toThrow(InvalidTokenException::class, 'expiration (exp)');

    $tokenWithoutIat = signTestJwt($secret, static fn($b) => $b
        ->issuedBy('https://api.larapix.test')
        ->relatedTo('1')
        ->expiresAt(new DateTimeImmutable('+300 seconds'))
        ->withClaim('sid', Uuid::generate())
        ->withClaim('email', 'alice@larapix.test')
        ->withClaim('name', 'Alice'));

    expect(static fn() => $service->verify($tokenWithoutIat))
        ->toThrow(InvalidTokenException::class, 'issued-at (iat)')
        ->and($service->decodeSessionIgnoringExpiry($tokenWithoutIat))->toBeNull();
});

it('rejects JWTs whose issuer (iss) does not match configured JWT_ISSUER', function (): void {
    $secret = str_repeat('b', 32);
    $issuerA = new LcobucciJwtTokenService(secret: $secret, issuer: 'https://service-a.test');
    $issuerB = new LcobucciJwtTokenService(secret: $secret, issuer: 'https://service-b.test');

    $issued = $issuerA->issue(new AuthIdentity(7, 'bob@larapix.test', 'Bob'));

    expect(static fn() => $issuerB->verify($issued->accessToken))
        ->toThrow(InvalidTokenException::class, 'issuer (iss)');
});

it('enforces optional JWT audience (aud) when configured while staying opt-in by default', function (): void {
    $secret = str_repeat('c', 32);
    $serviceWithAud = new LcobucciJwtTokenService(
        secret: $secret,
        issuer: 'https://api.larapix.test',
        audience: 'larapix-mobile',
    );
    $serviceWrongAud = new LcobucciJwtTokenService(
        secret: $secret,
        issuer: 'https://api.larapix.test',
        audience: 'larapix-admin',
    );
    $serviceNoAud = new LcobucciJwtTokenService(
        secret: $secret,
        issuer: 'https://api.larapix.test',
    );

    $issued = $serviceWithAud->issue(new AuthIdentity(10, 'carol@larapix.test', 'Carol', ['user'], ['users.read']));

    // Matching string aud succeeds
    $verified = $serviceWithAud->verify($issued->accessToken);
    expect($verified->id)->toBe(10)
        ->and($verified->claims['iss'])->toBe('https://api.larapix.test')
        ->and($verified->claims['aud'])->toBe('larapix-mobile');

    // Mismatched aud fails
    expect(static fn() => $serviceWrongAud->verify($issued->accessToken))
        ->toThrow(InvalidTokenException::class, 'audience (aud)');

    // Token without aud fails when audience is configured
    $tokenWithoutAud = $serviceNoAud->issue(new AuthIdentity(10, 'carol@larapix.test', 'Carol'))->accessToken;
    expect(static fn() => $serviceWithAud->verify($tokenWithoutAud))
        ->toThrow(InvalidTokenException::class, 'audience (aud)');

    // Multi-audience array containing expected audience succeeds
    $multiAudToken = signTestJwt($secret, static fn($b) => $b
        ->issuedBy('https://api.larapix.test')
        ->permittedFor('other-service', 'larapix-mobile')
        ->relatedTo('10')
        ->issuedAt(new DateTimeImmutable('now'))
        ->expiresAt(new DateTimeImmutable('+300 seconds'))
        ->withClaim('email', 'carol@larapix.test')
        ->withClaim('name', 'Carol'));
    expect($serviceWithAud->verify($multiAudToken)->email)->toBe('carol@larapix.test');

    // Default audience=null ignores aud cleanly
    expect($serviceNoAud->verify($issued->accessToken)->email)->toBe('carol@larapix.test');
});

it('binds UUID sid claim and supports decodeSessionIgnoringExpiry for expired-Bearer logout', function (): void {
    $secret = str_repeat('d', 32);
    $service = new LcobucciJwtTokenService(secret: $secret, issuer: 'https://api.larapix.test', audience: 'larapix-web');
    $sid = Uuid::generate();

    $issued = $service->issue(new AuthIdentity(42, 'dave@larapix.test', 'Dave'), $sid);
    $verified = $service->verify($issued->accessToken);
    expect($verified->claims['sid'])->toBe($sid);

    // Validly signed but expired token is rejected by verify(), yet accepted by decodeSessionIgnoringExpiry()
    $expiredToken = signTestJwt($secret, static fn($b) => $b
        ->issuedBy('https://api.larapix.test')
        ->permittedFor('larapix-web')
        ->relatedTo('42')
        ->issuedAt(new DateTimeImmutable('-3600 seconds'))
        ->canOnlyBeUsedAfter(new DateTimeImmutable('-3600 seconds'))
        ->expiresAt(new DateTimeImmutable('-60 seconds'))
        ->withClaim('sid', $sid)
        ->withClaim('email', 'dave@larapix.test')
        ->withClaim('name', 'Dave'));

    expect(static fn() => $service->verify($expiredToken))
        ->toThrow(InvalidTokenException::class);

    expect($service->decodeSessionIgnoringExpiry($expiredToken))->toBe([
        'user_id' => 42,
        'session_id' => $sid,
    ]);

    // Wrong signature or wrong issuer MUST still return null
    $forged = signTestJwt(str_repeat('z', 32), static fn($b) => $b
        ->issuedBy('https://api.larapix.test')
        ->permittedFor('larapix-web')
        ->relatedTo('42')
        ->issuedAt(new DateTimeImmutable('-3600 seconds'))
        ->expiresAt(new DateTimeImmutable('-60 seconds'))
        ->withClaim('sid', $sid));

    expect($service->decodeSessionIgnoringExpiry($forged))->toBeNull();
});
