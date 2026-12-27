<?php

declare(strict_types=1);

namespace Larapi\Core\Runtime;

use Larapi\Core\Http\Request;
use Symfony\Component\HttpFoundation\Response;

interface HttpRuntimeInterface
{
    public function name(): string;

    public function run(): int;

    public function handleOnce(Request $request): Response;

    public function isPersistent(): bool;
}
