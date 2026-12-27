<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use Closure;
use Larapi\Core\Contracts\AuthGuardInterface;
use Larapi\Core\Http\ApiResponse;
use Larapi\Core\Http\Middleware\MiddlewareInterface;
use Larapi\Core\Http\Request;
use Larapi\Core\Http\RequestContext;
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
