<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Application\Env;
use Psr\Log\LoggerInterface;

/**
 * Development/testing fallback OTP delivery adapter.
 * Fails closed outside explicit `local` and `testing` environments until a real
 * OtpDeliveryInterface implementation is bound.
 */
final class LogOtpDelivery implements OtpDeliveryInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $environment = 'production',
    ) {}

    public function send(string $email, string $code, int $ttlSeconds, string $recipientName): void
    {
        if (! Env::isDevelopmentEnvironment($this->environment)) {
            throw new ConfigurationException(sprintf(
                'AUTH_OTP_ENABLED is true in "%s" environment, but no production OtpDeliveryInterface implementation is bound.',
                Env::normalizeEnvironment($this->environment) !== '' ? Env::normalizeEnvironment($this->environment) : 'unknown',
            ));
        }

        $this->logger->info('Login OTP issued (local/testing log delivery).', [
            'email' => $email,
            'recipient' => $recipientName,
            'otp_code' => $code,
            'ttl_seconds' => $ttlSeconds,
        ]);
    }
}
