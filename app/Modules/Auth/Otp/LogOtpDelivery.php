<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

use Larapix\Core\Application\ConfigurationException;
use Psr\Log\LoggerInterface;

/**
 * Development/testing fallback OTP delivery adapter.
 * Fails closed in production until a real OtpDeliveryInterface implementation is bound.
 */
final class LogOtpDelivery implements OtpDeliveryInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $environment = 'production',
    ) {}

    public function send(string $email, string $code, int $ttlSeconds, string $recipientName): void
    {
        if ($this->environment === 'production') {
            throw new ConfigurationException(
                'AUTH_OTP_ENABLED is true in production, but no production OtpDeliveryInterface implementation is bound.',
            );
        }

        $this->logger->info('Login OTP issued (non-production log delivery).', [
            'email' => $email,
            'recipient' => $recipientName,
            'otp_code' => $code,
            'ttl_seconds' => $ttlSeconds,
        ]);
    }
}
