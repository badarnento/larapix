<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Modules\Auth\Otp\OtpService;
use App\Modules\Auth\Otp\TurnstileVerifierInterface;
use App\Modules\Auth\RefreshTokens\RefreshTokenService;
use Larapix\Core\Contracts\PasswordHasherInterface;

final class LoginService
{
    /**
     * Cached dummy password hash computed with the configured PasswordHasherInterface
     * (matching the exact algorithm and work factor) so missing-account timing matches
     * valid-account verification.
     */
    private ?string $dummyPasswordHash = null;

    public function __construct(
        private readonly UserCredentialsProviderInterface $credentialsProvider,
        private readonly RbacRepositoryInterface $rbac,
        private readonly PasswordHasherInterface $hasher,
        private readonly RefreshTokenService $refreshTokens,
        private readonly OtpService $otp,
        private readonly TurnstileVerifierInterface $turnstile,
        private readonly bool $turnstileEnabled = false,
    ) {}

    /**
     * Authenticates credentials (and Turnstile when enabled).
     * Returns an IssuedToken immediately when AUTH_OTP_ENABLED=false,
     * or triggers a 6-digit OTP challenge when AUTH_OTP_ENABLED=true.
     *
     * @return IssuedToken|array{otp_required: true, expires_in: int}
     */
    public function login(
        string $email,
        string $password,
        ?string $turnstileToken = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): IssuedToken|array {
        if ($this->turnstileEnabled) {
            $this->turnstile->verify($turnstileToken, $ipAddress);
        }

        $credentials = $this->authenticateCredentials($email, $password);

        if ($this->otp->isEnabled()) {
            return $this->otp->issue($credentials->email, $credentials->name);
        }

        return $this->issueSessionFor($credentials, $ipAddress, $userAgent);
    }

    /**
     * Explicit OTP issuance/resend endpoint.
     *
     * @return array{otp_required: true, expires_in: int}
     */
    public function sendOtp(
        string $email,
        string $password,
        ?string $turnstileToken = null,
        ?string $ipAddress = null,
    ): array {
        if (! $this->otp->isEnabled()) {
            throw Otp\OtpException::disabled();
        }

        if ($this->turnstileEnabled) {
            $this->turnstile->verify($turnstileToken, $ipAddress);
        }

        $credentials = $this->authenticateCredentials($email, $password);

        return $this->otp->issue($credentials->email, $credentials->name);
    }

    /**
     * Verifies Turnstile (when enabled) and atomically consumes the 6-digit OTP
     * before creating the authenticated refresh session.
     */
    public function verifyOtp(
        string $email,
        string $otp,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?string $turnstileToken = null,
    ): IssuedToken {
        if ($this->turnstileEnabled) {
            $this->turnstile->verify($turnstileToken, $ipAddress);
        }

        $this->otp->verifyAndConsume($email, $otp);

        $credentials = $this->credentialsProvider->findCredentialsByEmail(strtolower(trim($email)));

        if ($credentials === null || ! $credentials->isActive) {
            throw Otp\OtpException::invalidOrExpired();
        }

        return $this->issueSessionFor($credentials, $ipAddress, $userAgent);
    }

    private function authenticateCredentials(string $email, string $password): UserCredentials
    {
        $credentials = $this->credentialsProvider->findCredentialsByEmail(strtolower(trim($email)));
        $hashToCheck = $credentials !== null ? $credentials->passwordHash : $this->dummyHash();
        $passwordValid = $this->hasher->verify($password, $hashToCheck);

        // Return identical generic error for nonexistent, invalid-password, and inactive accounts
        // to eliminate credential-stuffing and account-existence oracles.
        if ($credentials === null || ! $passwordValid || ! $credentials->isActive) {
            throw InvalidCredentialsException::invalid();
        }

        return $credentials;
    }

    private function dummyHash(): string
    {
        if ($this->dummyPasswordHash === null) {
            $this->dummyPasswordHash = $this->hasher->hash('larapix-dummy-timing-guard');
        }

        return $this->dummyPasswordHash;
    }

    private function issueSessionFor(
        UserCredentials $credentials,
        ?string $ipAddress,
        ?string $userAgent,
    ): IssuedToken {
        $identity = new AuthIdentity(
            id: $credentials->id,
            email: $credentials->email,
            name: $credentials->name,
            roles: $this->rbac->getRolesForUser($credentials->id),
            permissions: $this->rbac->getPermissionsForUser($credentials->id),
        );

        return $this->refreshTokens->createSession(
            identity: $identity,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
        );
    }
}
