<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Contracts\PasswordHasherInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Configurable 6-digit login OTP service with resend cooldown,
 * increment-before-compare brute-force protection, and atomic single-use consumption.
 */
final class OtpService
{
    public function __construct(
        private readonly OtpRepositoryInterface $otps,
        private readonly OtpDeliveryInterface $delivery,
        private readonly PasswordHasherInterface $hasher,
        private readonly LoggerInterface $logger,
        private readonly bool $enabled = false,
        private readonly int $ttlSeconds = 300,
        private readonly int $resendCooldownSeconds = 60,
        private readonly int $maxAttempts = 5,
    ) {}

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @return array{otp_required: true, expires_in: int}
     */
    public function issue(string $email, string $recipientName): array
    {
        if (! $this->enabled) {
            throw OtpException::disabled();
        }

        $normalizedEmail = strtolower(trim($email));
        $emailHash = hash('sha256', $normalizedEmail);
        $now = time();

        $existing = $this->otps->findByEmailHash($emailHash);

        if ($existing !== null && ! $existing->isExpired($now) && $existing->isResendRateLimited($now)) {
            throw OtpException::rateLimited();
        }

        $ttl = max(60, $this->ttlSeconds);
        $cooldown = max(10, $this->resendCooldownSeconds);
        $code = (string) random_int(100000, 999999);
        $otpHash = $this->hasher->hash($code);

        $this->otps->upsert(
            emailHash: $emailHash,
            otpHash: $otpHash,
            expiresAt: $now + $ttl,
            resendAvailableAt: $now + $cooldown,
        );

        try {
            $this->delivery->send($normalizedEmail, $code, $ttl, $recipientName);
        } catch (ConfigurationException $exception) {
            $this->otps->deleteByEmailHash($emailHash);

            throw $exception;
        } catch (Throwable $exception) {
            $this->otps->deleteByEmailHash($emailHash);
            $this->logger->error('Failed to deliver login OTP.', [
                'error' => $exception->getMessage(),
            ]);

            throw OtpException::deliveryFailed($exception);
        }

        return [
            'otp_required' => true,
            'expires_in' => $ttl,
        ];
    }

    public function verifyAndConsume(string $email, string $code): void
    {
        if (! $this->enabled) {
            throw OtpException::disabled();
        }

        $emailHash = hash('sha256', strtolower(trim($email)));
        $record = $this->otps->findByEmailHash($emailHash);

        if ($record === null) {
            throw OtpException::invalidOrExpired();
        }

        if ($record->isExpired()) {
            $this->otps->deleteByEmailHash($emailHash);

            throw OtpException::invalidOrExpired();
        }

        // Count attempts before comparing so parallel guesses cannot bypass maxAttempts
        $maxAttempts = max(1, $this->maxAttempts);
        $attempts = $this->otps->incrementAttempts($emailHash);

        if ($attempts > $maxAttempts) {
            $this->otps->deleteByEmailHash($emailHash);

            throw OtpException::tooManyAttempts();
        }

        if (! $this->hasher->verify(trim($code), $record->otpHash)) {
            if ($attempts >= $maxAttempts) {
                $this->otps->deleteByEmailHash($emailHash);

                throw OtpException::tooManyAttempts();
            }

            throw OtpException::invalidOrExpired();
        }

        if (! $this->otps->consumeIfHashMatches($emailHash, $record->otpHash)) {
            throw OtpException::invalidOrExpired();
        }
    }
}
