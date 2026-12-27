<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use Closure;
use Larapix\Core\Contracts\AuthGuardInterface;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\Middleware\MiddlewareInterface;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly AuthGuardInterface $guard,
        private readonly RequestContext $context,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $identity = $this->guard->authenticate($request);

        if ($identity === null) {
            return ApiResponse::unauthorized('Unauthenticated.', $this->context->requestId());
        }

        return $next($request);
    }
}
