<?php

declare(strict_types=1);

namespace Larapix\Core\Runtime;

use Larapix\Core\Http\Request;
use Symfony\Component\HttpFoundation\Response;

interface HttpRuntimeInterface
{
    public function name(): string;

    public function run(): int;

    public function handleOnce(Request $request): Response;

    public function isPersistent(): bool;
}
