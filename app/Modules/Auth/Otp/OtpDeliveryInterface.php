<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

/**
 * Pluggable transport for delivering 6-digit login OTP codes (SMTP, SES, WhatsApp, SMS).
 */
interface OtpDeliveryInterface
{
    public function send(string $email, string $code, int $ttlSeconds, string $recipientName): void;
}
