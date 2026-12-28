<?php

declare(strict_types=1);

use App\Modules\Auth\AuthIdentity;
use App\Modules\Auth\FirebaseJwtTokenService;
use App\Modules\Auth\InvalidTokenException;
use Firebase\JWT\JWT;

it('rejects JWTs missing an expiration (exp) claim even when validly signed', function (): void {
    $secret = str_repeat('a', 32);
    $service = new FirebaseJwtTokenService(secret: $secret, issuer: 'https://api.larapix.test');

    $tokenWithoutExp = JWT::encode([
        'iss' => 'https://api.larapix.test',
        'sub' => '1',
        'iat' => time(),
        'email' => 'alice@larapix.test',
        'name' => 'Alice',
    ], $secret, 'HS256');

    expect(static fn() => $service->verify($tokenWithoutExp))
        ->toThrow(InvalidTokenException::class, 'expiration (exp)');

    $tokenWithoutIat = JWT::encode([
        'iss' => 'https://api.larapix.test',
        'sub' => '1',
        'sid' => \Larapix\Core\Application\Uuid::generate(),
        'exp' => time() + 300,
        'email' => 'alice@larapix.test',
        'name' => 'Alice',
    ], $secret, 'HS256');

    expect(static fn() => $service->verify($tokenWithoutIat))
        ->toThrow(InvalidTokenException::class, 'issued-at (iat)')
        ->and($service->decodeSessionIgnoringExpiry($tokenWithoutIat))->toBeNull();
});

it('rejects JWTs whose issuer (iss) does not match configured JWT_ISSUER', function (): void {
    $secret = str_repeat('b', 32);
    $issuerA = new FirebaseJwtTokenService(secret: $secret, issuer: 'https://service-a.test');
    $issuerB = new FirebaseJwtTokenService(secret: $secret, issuer: 'https://service-b.test');

    $issued = $issuerA->issue(new AuthIdentity(7, 'bob@larapix.test', 'Bob'));

    expect(static fn() => $issuerB->verify($issued->accessToken))
        ->toThrow(InvalidTokenException::class, 'issuer (iss)');
});

it('enforces optional JWT audience (aud) when configured while staying opt-in by default', function (): void {
    $secret = str_repeat('c', 32);
    $serviceWithAud = new FirebaseJwtTokenService(
        secret: $secret,
        issuer: 'https://api.larapix.test',
        audience: 'larapix-mobile',
    );
    $serviceWrongAud = new FirebaseJwtTokenService(
        secret: $secret,
        issuer: 'https://api.larapix.test',
        audience: 'larapix-admin',
    );
    $serviceNoAud = new FirebaseJwtTokenService(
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
    $multiAudToken = JWT::encode([
        'iss' => 'https://api.larapix.test',
        'aud' => ['other-service', 'larapix-mobile'],
        'sub' => '10',
        'iat' => time(),
        'exp' => time() + 300,
        'email' => 'carol@larapix.test',
        'name' => 'Carol',
    ], $secret, 'HS256');
    expect($serviceWithAud->verify($multiAudToken)->email)->toBe('carol@larapix.test');

    // Default audience=null ignores aud cleanly
    expect($serviceNoAud->verify($issued->accessToken)->email)->toBe('carol@larapix.test');
});

it('binds UUID sid claim and supports decodeSessionIgnoringExpiry for expired-Bearer logout', function (): void {
    $secret = str_repeat('d', 32);
    $service = new FirebaseJwtTokenService(secret: $secret, issuer: 'https://api.larapix.test', audience: 'larapix-web');
    $sid = \Larapix\Core\Application\Uuid::generate();

    $issued = $service->issue(new AuthIdentity(42, 'dave@larapix.test', 'Dave'), $sid);
    $verified = $service->verify($issued->accessToken);
    expect($verified->claims['sid'])->toBe($sid);

    // Validly signed but expired token is rejected by verify(), yet accepted by decodeSessionIgnoringExpiry()
    $expiredToken = JWT::encode([
        'iss' => 'https://api.larapix.test',
        'aud' => 'larapix-web',
        'sub' => '42',
        'sid' => $sid,
        'iat' => time() - 3600,
        'nbf' => time() - 3600,
        'exp' => time() - 60,
        'email' => 'dave@larapix.test',
        'name' => 'Dave',
    ], $secret, 'HS256');

    expect(static fn() => $service->verify($expiredToken))
        ->toThrow(InvalidTokenException::class);

    expect($service->decodeSessionIgnoringExpiry($expiredToken))->toBe([
        'user_id' => 42,
        'session_id' => $sid,
    ]);

    // Wrong signature or wrong issuer MUST still return null
    $forged = JWT::encode([
        'iss' => 'https://api.larapix.test',
        'aud' => 'larapix-web',
        'sub' => '42',
        'sid' => $sid,
        'iat' => time() - 3600,
        'exp' => time() - 60,
    ], str_repeat('z', 32), 'HS256');

    expect($service->decodeSessionIgnoringExpiry($forged))->toBeNull();
});
