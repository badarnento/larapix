<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Modules\Auth\Otp\OtpService;
use App\Modules\Auth\Otp\TurnstileVerifierInterface;
use App\Modules\Auth\RefreshTokens\RefreshTokenService;
use Closure;
use Larapix\Core\Contracts\PasswordHasherInterface;
use Larapix\Core\Contracts\TransactionManagerInterface;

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
        private readonly ?TransactionManagerInterface $transactions = null,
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
            return $this->otp->issue($credentials->email, $credentials->name, $credentials->id);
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

        return $this->otp->issue($credentials->email, $credentials->name, $credentials->id);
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

        $record = $this->otp->verifyAndConsume($email, $otp);
        $normalizedEmail = strtolower(trim($email));
        $credentials = $this->credentialsProvider->findCredentialsByEmail($normalizedEmail);

        if (
            $credentials === null
            || ! $credentials->isActive
            || $record->userId === null
            || (string) $credentials->id !== (string) $record->userId
        ) {
            throw Otp\OtpException::invalidOrExpired();
        }

        return $this->issueSessionFor($credentials, $ipAddress, $userAgent, verifyPasswordHash: false);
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
        UserCredentials $verifiedCredentials,
        ?string $ipAddress,
        ?string $userAgent,
        bool $verifyPasswordHash = true,
    ): IssuedToken {
        return $this->inTransaction(function () use ($verifiedCredentials, $ipAddress, $userAgent, $verifyPasswordHash): IssuedToken {
            // Serialize against concurrent password changes, role updates, and account deactivation
            $this->refreshTokens->lockUser($verifiedCredentials->id);

            $fresh = $this->credentialsProvider->findCredentialsById($verifiedCredentials->id);

            if (
                $fresh === null
                || ! $fresh->isActive
                || $fresh->email !== $verifiedCredentials->email
                || ($verifyPasswordHash && ! hash_equals($verifiedCredentials->passwordHash, $fresh->passwordHash))
            ) {
                throw InvalidCredentialsException::invalid();
            }

            $identity = new AuthIdentity(
                id: $fresh->id,
                email: $fresh->email,
                name: $fresh->name,
                roles: $this->rbac->getRolesForUser($fresh->id),
                permissions: $this->rbac->getPermissionsForUser($fresh->id),
            );

            return $this->refreshTokens->createSession(
                identity: $identity,
                ipAddress: $ipAddress,
                userAgent: $userAgent,
            );
        });
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function inTransaction(Closure $callback): mixed
    {
        if ($this->transactions !== null) {
            return $this->transactions->runInTransaction($callback);
        }

        return $callback();
    }
}
