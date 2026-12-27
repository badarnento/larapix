<?php

declare(strict_types=1);

namespace App\Modules\Auth\Otp;

interface TurnstileVerifierInterface
{
    public function verify(?string $token, ?string $ipAddress = null): void;
}
