<?php

declare(strict_types=1);

namespace Larapix\Core\Services;

use Illuminate\Encryption\Encrypter;
use Larapix\Core\Application\ConfigurationException;
use Larapix\Core\Contracts\EncrypterInterface;

/**
 * AES-256-CBC encrypter powered by illuminate/encryption.
 * Fails closed unless APP_KEY decodes to exactly 32 random bytes.
 */
final class AesEncrypterAdapter implements EncrypterInterface
{
    private ?Encrypter $encrypter = null;

    public function __construct(
        private readonly ?string $rawKey,
    ) {}

    public function encrypt(string $plainText): string
    {
        return $this->encrypter()->encryptString($plainText);
    }

    public function decrypt(string $cipherText): string
    {
        return $this->encrypter()->decryptString($cipherText);
    }

    private function encrypter(): Encrypter
    {
        if ($this->encrypter !== null) {
            return $this->encrypter;
        }

        if ($this->rawKey === null || $this->rawKey === '') {
            throw new ConfigurationException('APP_KEY must be configured before using encryption.');
        }

        $decoded = str_starts_with($this->rawKey, 'base64:')
            ? base64_decode(substr($this->rawKey, 7), true)
            : $this->rawKey;

        if (! is_string($decoded) || strlen($decoded) !== 32) {
            throw new ConfigurationException('APP_KEY must decode to exactly 32 bytes for AES-256-CBC encryption.');
        }

        $this->encrypter = new Encrypter($decoded, 'AES-256-CBC');

        return $this->encrypter;
    }
}
