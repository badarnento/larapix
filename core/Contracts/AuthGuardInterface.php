<?php

declare(strict_types=1);

namespace Larapix\Core\Contracts;

use Larapix\Core\Http\Request;

/**
 * Worker-safe authentication guard contract.
 * Extends ResettableInterface so guard user state is guaranteed wiped between worker requests.
 */
interface AuthGuardInterface extends ResettableInterface
{
    public function authenticate(Request $request): ?AuthenticatableInterface;

    public function user(): ?AuthenticatableInterface;

    public function setUser(?AuthenticatableInterface $user): void;
}
