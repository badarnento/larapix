<?php

declare(strict_types=1);

namespace Larapix\Core\Http\Middleware;

use Closure;
use Larapix\Core\Http\Request;
use Symfony\Component\HttpFoundation\Response;

interface MiddlewareInterface
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response;
}
