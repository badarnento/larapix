<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

use Larapix\Core\Application\ConfigurationException;
use Psr\Log\LoggerInterface;

/**
 * Native ext-curl Cloudflare Turnstile verifier with zero extra Composer dependencies.
 * Fails closed when enabled without AUTH_TURNSTILE_SECRET.
 */
final class CloudflareTurnstileVerifier implements TurnstileVerifierInterface
{
    public function __construct(
        private readonly ?string $secret,
        private readonly LoggerInterface $logger,
        private readonly string $verifyUrl = 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        private readonly int $timeoutSeconds = 5,
    ) {}

    public function verify(?string $token, ?string $ipAddress = null): void
    {
        if ($this->secret === null || trim($this->secret) === '') {
            throw new ConfigurationException('AUTH_TURNSTILE_SECRET must be configured when AUTH_TURNSTILE_ENABLED is true.');
        }

        if ($token === null || trim($token) === '') {
            throw TurnstileException::missingToken();
        }

        if (! function_exists('curl_init')) {
            throw new ConfigurationException('ext-curl is required for CloudflareTurnstileVerifier.');
        }

        $payload = [
            'secret' => trim($this->secret),
            'response' => trim($token),
        ];

        if ($ipAddress !== null && trim($ipAddress) !== '') {
            $payload['remoteip'] = trim($ipAddress);
        }

        $handle = curl_init($this->verifyUrl);

        if ($handle === false) {
            throw TurnstileException::verificationFailed();
        }

        try {
            curl_setopt_array($handle, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($payload),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => max(1, $this->timeoutSeconds),
                CURLOPT_CONNECTTIMEOUT => max(1, min(3, $this->timeoutSeconds)),
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ]);

            $response = curl_exec($handle);
            $statusCode = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

            if (! is_string($response) || $statusCode < 200 || $statusCode >= 300) {
                $this->logger->warning('Turnstile siteverify request failed.', [
                    'status_code' => $statusCode,
                    'curl_error' => curl_error($handle),
                ]);

                throw TurnstileException::verificationFailed();
            }
        } finally {
            curl_close($handle);
        }

        $decoded = json_decode($response, true);

        if (! is_array($decoded) || ($decoded['success'] ?? false) !== true) {
            throw TurnstileException::verificationFailed();
        }
    }
}
