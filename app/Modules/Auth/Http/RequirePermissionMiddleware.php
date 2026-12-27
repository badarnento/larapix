<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use App\Modules\Auth\AuthIdentity;
use App\Modules\Auth\Rbac\RbacService;
use Closure;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces RBAC permission grants on a route (`permission:users.write` or `permission:users.write|roles.manage`).
 */
final class RequirePermissionMiddleware
{
    public function __construct(
        private readonly RbacService $rbac,
        private readonly RequestContext $context,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $this->context->user();

        if (! $user instanceof AuthIdentity) {
            return ApiResponse::unauthorized('Unauthenticated.', $this->context->requestId());
        }

        $required = $this->parseList($permissions);

        if (! $this->rbac->hasAnyPermission($user, $required)) {
            return ApiResponse::forbidden('Insufficient permissions.', $this->context->requestId());
        }

        return $next($request);
    }

    /**
     * @param  array<array-key, string>  $raw
     * @return list<string>
     */
    private function parseList(array $raw): array
    {
        $items = [];

        foreach ($raw as $entry) {
            foreach (explode('|', $entry) as $part) {
                $trimmed = trim($part);

                if ($trimmed !== '') {
                    $items[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($items));
    }
}
