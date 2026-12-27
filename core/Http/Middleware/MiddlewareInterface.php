<?php

declare(strict_types=1);

namespace Larapi\Core\Http\Middleware;

use Closure;
use Larapi\Core\Http\Request;
use Symfony\Component\HttpFoundation\Response;

interface MiddlewareInterface
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response;
}
