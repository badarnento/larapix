<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use App\Modules\Auth\ChangePasswordService;
use App\Modules\Auth\InvalidCredentialsException;
use App\Modules\Auth\IssuedToken;
use App\Modules\Auth\LoginService;
use App\Modules\Auth\Otp\OtpException;
use App\Modules\Auth\Otp\TurnstileException;
use App\Modules\Auth\Rbac\AdminLockoutException;
use App\Modules\Auth\Rbac\RbacService;
use App\Modules\Auth\Rbac\RbacUserNotFoundException;
use App\Modules\Auth\Rbac\RoleDefinition;
use App\Modules\Auth\Rbac\RoleNotFoundException;
use App\Modules\Auth\RefreshTokens\InvalidRefreshTokenException;
use App\Modules\Auth\RefreshTokens\RefreshCookieFactory;
use App\Modules\Auth\RefreshTokens\RefreshTokenService;
use Illuminate\Http\JsonResponse;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Symfony\Component\HttpFoundation\Response;

final class AuthController
{
    public function __construct(
        private readonly LoginService $loginService,
        private readonly RefreshTokenService $refreshTokens,
        private readonly RefreshCookieFactory $cookies,
        private readonly ChangePasswordService $changePassword,
        private readonly RbacService $rbac,
        private readonly RequestContext $context,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $result = $this->loginService->login(
                email: is_string($data['email'] ?? null) ? $data['email'] : '',
                password: is_string($data['password'] ?? null) ? $data['password'] : '',
                turnstileToken: is_string($data['turnstile_token'] ?? null) ? $data['turnstile_token'] : null,
                ipAddress: $request->request()->ip(),
                userAgent: $request->request()->userAgent(),
            );
        } catch (TurnstileException $exception) {
            return ApiResponse::error(
                message: $exception->getMessage(),
                status: Response::HTTP_BAD_REQUEST,
                requestId: $this->context->requestId(),
            );
        } catch (OtpException $exception) {
            return ApiResponse::error(
                message: $exception->getMessage(),
                status: $exception->statusCode,
                requestId: $this->context->requestId(),
            );
        } catch (InvalidCredentialsException $exception) {
            return ApiResponse::unauthorized($exception->getMessage(), $this->context->requestId());
        }

        if (! $result instanceof IssuedToken) {
            return ApiResponse::success(
                data: $result,
                message: 'OTP has been sent',
                requestId: $this->context->requestId(),
            );
        }

        return $this->respondWithSession($result, 'Authenticated successfully', includeUser: true);
    }

    public function sendOtp(LoginRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $result = $this->loginService->sendOtp(
                email: is_string($data['email'] ?? null) ? $data['email'] : '',
                password: is_string($data['password'] ?? null) ? $data['password'] : '',
                turnstileToken: is_string($data['turnstile_token'] ?? null) ? $data['turnstile_token'] : null,
                ipAddress: $request->request()->ip(),
            );
        } catch (TurnstileException $exception) {
            return ApiResponse::error(
                message: $exception->getMessage(),
                status: Response::HTTP_BAD_REQUEST,
                requestId: $this->context->requestId(),
            );
        } catch (OtpException $exception) {
            return ApiResponse::error(
                message: $exception->getMessage(),
                status: $exception->statusCode,
                requestId: $this->context->requestId(),
            );
        } catch (InvalidCredentialsException $exception) {
            return ApiResponse::unauthorized($exception->getMessage(), $this->context->requestId());
        }

        return ApiResponse::success(
            data: $result,
            message: 'OTP has been sent',
            requestId: $this->context->requestId(),
        );
    }

    public function verifyOtp(VerifyOtpRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $token = $this->loginService->verifyOtp(
                email: is_string($data['email'] ?? null) ? $data['email'] : '',
                otp: is_string($data['otp'] ?? null) ? $data['otp'] : '',
                ipAddress: $request->request()->ip(),
                userAgent: $request->request()->userAgent(),
                turnstileToken: is_string($data['turnstile_token'] ?? null) ? $data['turnstile_token'] : null,
            );
        } catch (TurnstileException $exception) {
            return ApiResponse::error(
                message: $exception->getMessage(),
                status: Response::HTTP_BAD_REQUEST,
                requestId: $this->context->requestId(),
            );
        } catch (OtpException $exception) {
            return ApiResponse::error(
                message: $exception->getMessage(),
                status: $exception->statusCode,
                requestId: $this->context->requestId(),
            );
        } catch (InvalidCredentialsException $exception) {
            return ApiResponse::unauthorized($exception->getMessage(), $this->context->requestId());
        }

        return $this->respondWithSession($token, 'Authenticated successfully', includeUser: true);
    }

    public function refresh(RefreshTokenRequest $request): JsonResponse
    {
        $data = $request->validated();
        $plainToken = $this->extractRefreshToken(
            $request->request(),
            is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
        );

        if ($plainToken === null) {
            return ApiResponse::unauthorized('Refresh token is missing.', $this->context->requestId());
        }

        try {
            $token = $this->refreshTokens->refresh(
                plainToken: $plainToken,
                ipAddress: $request->request()->ip(),
                userAgent: $request->request()->userAgent(),
            );
        } catch (InvalidRefreshTokenException|InvalidCredentialsException $exception) {
            return ApiResponse::unauthorized($exception->getMessage(), $this->context->requestId());
        }

        return $this->respondWithSession($token, 'Token refreshed successfully', includeUser: false);
    }

    public function logout(LogoutRequest $request): JsonResponse
    {
        $data = $request->validated();
        $httpRequest = $request->request();
        $plainRefreshToken = $this->extractRefreshToken(
            $httpRequest,
            is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null,
        );

        $revoked = $this->refreshTokens->logout(
            bearerToken: $httpRequest->bearerToken(),
            plainRefreshToken: $plainRefreshToken,
        );

        $response = ApiResponse::success(
            data: ['revoked' => $revoked],
            message: 'Logged out successfully',
            requestId: $this->context->requestId(),
        );

        if ($this->cookies->usesCookie() && $httpRequest->cookies->has($this->cookies->cookieName())) {
            $response->headers->setCookie($this->cookies->makeExpiredCookie());
        }

        return $response;
    }

    public function logoutAll(): JsonResponse
    {
        $user = $this->context->user();

        if ($user === null) {
            return ApiResponse::unauthorized('Unauthenticated.', $this->context->requestId());
        }

        $revokedSessions = $this->refreshTokens->logoutAll($user->getAuthIdentifier());

        $response = ApiResponse::success(
            data: ['revoked_sessions' => $revokedSessions],
            message: 'All sessions revoked successfully',
            requestId: $this->context->requestId(),
        );

        if ($this->cookies->usesCookie()) {
            $response->headers->setCookie($this->cookies->makeExpiredCookie());
        }

        return $response;
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $this->context->user();

        if ($user === null) {
            return ApiResponse::unauthorized('Unauthenticated.', $this->context->requestId());
        }

        $data = $request->validated();

        try {
            $revokedSessions = $this->changePassword->change(
                userId: $user->getAuthIdentifier(),
                currentPassword: is_string($data['current_password'] ?? null) ? $data['current_password'] : '',
                newPassword: is_string($data['new_password'] ?? null) ? $data['new_password'] : '',
            );
        } catch (InvalidCredentialsException $exception) {
            return ApiResponse::unauthorized($exception->getMessage(), $this->context->requestId());
        }

        $response = ApiResponse::success(
            data: ['revoked_sessions' => $revokedSessions],
            message: 'Password changed successfully. Please sign in again.',
            requestId: $this->context->requestId(),
        );

        if ($this->cookies->usesCookie()) {
            $response->headers->setCookie($this->cookies->makeExpiredCookie());
        }

        return $response;
    }

    public function me(): JsonResponse
    {
        $user = $this->context->user();

        if ($user === null) {
            return ApiResponse::unauthorized('Unauthenticated.', $this->context->requestId());
        }

        return ApiResponse::success(
            data: [
                'id' => $user->getAuthIdentifier(),
                ...$user->getAuthClaims(),
            ],
            message: 'Authenticated user retrieved',
            requestId: $this->context->requestId(),
        );
    }

    public function roles(): JsonResponse
    {
        $items = array_map(
            static fn(RoleDefinition $role): array => $role->toArray(),
            $this->rbac->listRoles(),
        );

        return ApiResponse::success(
            data: $items,
            message: 'Roles retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function syncUserRoles(string $id, SyncUserRolesRequest $request): JsonResponse
    {
        if (! ctype_digit($id)) {
            return ApiResponse::notFound('User not found.', $this->context->requestId());
        }

        $data = $request->validated();
        $rawRoles = is_array($data['roles'] ?? null) ? $data['roles'] : [];
        $roleSlugs = array_values(array_filter($rawRoles, 'is_string'));

        try {
            $result = $this->rbac->syncUserRoles(
                userId: (int) $id,
                roleSlugs: $roleSlugs,
                actorUserId: $this->context->user()?->getAuthIdentifier(),
            );
        } catch (AdminLockoutException $exception) {
            return ApiResponse::error(
                message: $exception->getMessage(),
                status: Response::HTTP_CONFLICT,
                requestId: $this->context->requestId(),
            );
        } catch (RoleNotFoundException $exception) {
            return ApiResponse::error(
                message: $exception->getMessage(),
                status: Response::HTTP_UNPROCESSABLE_ENTITY,
                requestId: $this->context->requestId(),
            );
        } catch (RbacUserNotFoundException $exception) {
            return ApiResponse::notFound($exception->getMessage(), $this->context->requestId());
        }

        return ApiResponse::success(
            data: $result,
            message: 'User roles updated successfully',
            requestId: $this->context->requestId(),
        );
    }

    private function respondWithSession(IssuedToken $token, string $message, bool $includeUser): JsonResponse
    {
        $response = ApiResponse::success(
            data: $token->toArray(
                includeRefreshToken: $this->cookies->usesBody(),
                includeUser: $includeUser,
            ),
            message: $message,
            requestId: $this->context->requestId(),
        );

        if ($this->cookies->usesCookie() && $token->refreshToken !== null && $token->refreshExpiresIn !== null) {
            $response->headers->setCookie(
                $this->cookies->makeCookie($token->refreshToken, $token->refreshExpiresIn),
            );
        }

        return $response;
    }

    private function extractRefreshToken(Request $request, ?string $bodyToken): ?string
    {
        if ($this->cookies->usesCookie()) {
            $cookieValue = $request->cookies->get($this->cookies->cookieName());

            if (is_string($cookieValue) && trim($cookieValue) !== '') {
                return trim($cookieValue);
            }
        }

        if ($this->cookies->usesBody() && $bodyToken !== null && trim($bodyToken) !== '') {
            return trim($bodyToken);
        }

        return null;
    }
}
