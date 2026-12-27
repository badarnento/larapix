<?php

declare(strict_types=1);

namespace App\Modules\Auth;

final readonly class IssuedToken
{
    /**
     * @param  ?array{
     *     id: int|string,
     *     name: string,
     *     email: string,
     *     roles: list<string>,
     *     permissions: list<string>
     * }  $user
     */
    public function __construct(
        public string $accessToken,
        public string $tokenType,
        public int $expiresIn,
        public ?string $refreshToken = null,
        public ?int $refreshExpiresIn = null,
        public ?string $sessionId = null,
        public ?array $user = null,
    ) {}

    public function withRefreshToken(string $refreshToken, int $refreshExpiresIn): self
    {
        return new self(
            accessToken: $this->accessToken,
            tokenType: $this->tokenType,
            expiresIn: $this->expiresIn,
            refreshToken: $refreshToken,
            refreshExpiresIn: $refreshExpiresIn,
            sessionId: $this->sessionId,
            user: $this->user,
        );
    }

    public function withSessionId(string $sessionId): self
    {
        return new self(
            accessToken: $this->accessToken,
            tokenType: $this->tokenType,
            expiresIn: $this->expiresIn,
            refreshToken: $this->refreshToken,
            refreshExpiresIn: $this->refreshExpiresIn,
            sessionId: $sessionId,
            user: $this->user,
        );
    }

    public function withUser(AuthIdentity $identity): self
    {
        return new self(
            accessToken: $this->accessToken,
            tokenType: $this->tokenType,
            expiresIn: $this->expiresIn,
            refreshToken: $this->refreshToken,
            refreshExpiresIn: $this->refreshExpiresIn,
            sessionId: $this->sessionId,
            user: [
                'id' => $identity->id,
                'name' => $identity->name,
                'email' => $identity->email,
                'roles' => $identity->roles,
                'permissions' => $identity->permissions,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(bool $includeRefreshToken = true, bool $includeUser = true): array
    {
        $payload = [
            'access_token' => $this->accessToken,
            'token_type' => $this->tokenType,
            'expires_in' => $this->expiresIn,
        ];

        if ($includeRefreshToken && $this->refreshToken !== null && $this->refreshExpiresIn !== null) {
            $payload['refresh_token'] = $this->refreshToken;
            $payload['refresh_expires_in'] = $this->refreshExpiresIn;
        }

        if ($includeUser && $this->user !== null) {
            $payload['user'] = $this->user;
        }

        return $payload;
    }
}
