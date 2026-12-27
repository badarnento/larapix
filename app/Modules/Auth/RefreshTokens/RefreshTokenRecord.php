<?php

declare(strict_types=1);

namespace App\Modules\Auth\RefreshTokens;

final readonly class RefreshTokenRecord
{
    public function __construct(
        public int $id,
        public int|string $userId,
        public string $sessionId,
        public string $tokenHash,
        public string $accessTokenHash,
        public int $expiresAt,
        public ?string $previousTokenHash = null,
        public ?int $rotatedAt = null,
        public ?int $lastUsedAt = null,
        public ?int $revokedAt = null,
        public ?string $ipAddress = null,
        public ?string $userAgent = null,
    ) {}

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt <= ($now ?? time());
    }

    public function isActive(?int $now = null): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired($now);
    }
}
