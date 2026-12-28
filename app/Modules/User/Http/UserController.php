<?php

declare(strict_types=1);

namespace App\Modules\User\Http;

use App\Modules\Auth\Rbac\AdminLockoutException;
use App\Modules\User\EmailAlreadyTakenException;
use App\Modules\User\UserEntity;
use App\Modules\User\UserNotFoundException;
use App\Modules\User\UserService;
use Illuminate\Http\JsonResponse;
use Larapix\Core\Contracts\ConfigInterface;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\PageParams;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;
use Symfony\Component\HttpFoundation\Response;

final class UserController
{
    public function __construct(
        private readonly UserService $users,
        private readonly RequestContext $context,
        private readonly ?ConfigInterface $config = null,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $maxPerPage = $this->config?->int('http.pagination.max_per_page', 100) ?? 100;
        $maxOffset = $this->config?->int('http.pagination.max_offset', PageParams::DEFAULT_MAX_OFFSET) ?? PageParams::DEFAULT_MAX_OFFSET;
        $page = PageParams::fromRequest($request, defaultPerPage: 20, maxPerPage: $maxPerPage, maxOffset: $maxOffset);
        $result = $this->users->paginate($page->perPage, $page->offset());

        $items = array_map(
            $this->serializeUser(...),
            $result['items'],
        );

        return ApiResponse::paginated(
            items: $items,
            total: $result['total'],
            page: $page,
            message: 'Users retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function show(string $id): JsonResponse
    {
        if (! ctype_digit($id)) {
            return ApiResponse::notFound('User not found.', $this->context->requestId());
        }

        try {
            $user = $this->users->get((int) $id);
        } catch (UserNotFoundException $exception) {
            return ApiResponse::notFound($exception->getMessage(), $this->context->requestId());
        }

        return ApiResponse::success(
            data: $this->serializeUser($user),
            message: 'User retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            $user = $this->users->create(
                name: is_string($data['name'] ?? null) ? $data['name'] : '',
                email: is_string($data['email'] ?? null) ? $data['email'] : '',
                password: is_string($data['password'] ?? null) ? $data['password'] : '',
            );
        } catch (EmailAlreadyTakenException $exception) {
            return ApiResponse::error(
                message: $exception->getMessage(),
                status: Response::HTTP_CONFLICT,
                requestId: $this->context->requestId(),
            );
        }

        return ApiResponse::created(
            data: $this->serializeUser($user),
            message: 'User created successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function update(string $id, UpdateUserRequest $request): JsonResponse
    {
        if (! ctype_digit($id)) {
            return ApiResponse::notFound('User not found.', $this->context->requestId());
        }

        $data = $request->validated();

        try {
            $user = $this->users->update(
                id: (int) $id,
                name: is_string($data['name'] ?? null) ? $data['name'] : null,
                email: is_string($data['email'] ?? null) ? $data['email'] : null,
                isActive: array_key_exists('is_active', $data) ? (bool) $data['is_active'] : null,
                actorUserId: $this->context->user()?->getAuthIdentifier(),
            );
        } catch (UserNotFoundException $exception) {
            return ApiResponse::notFound($exception->getMessage(), $this->context->requestId());
        } catch (EmailAlreadyTakenException|AdminLockoutException $exception) {
            return ApiResponse::error(
                message: $exception->getMessage(),
                status: Response::HTTP_CONFLICT,
                requestId: $this->context->requestId(),
            );
        }

        return ApiResponse::success(
            data: $this->serializeUser($user),
            message: 'User updated successfully',
            requestId: $this->context->requestId(),
        );
    }

    public function destroy(string $id): Response
    {
        if (! ctype_digit($id)) {
            return ApiResponse::notFound('User not found.', $this->context->requestId());
        }

        try {
            $this->users->delete((int) $id, actorUserId: $this->context->user()?->getAuthIdentifier());
        } catch (UserNotFoundException $exception) {
            return ApiResponse::notFound($exception->getMessage(), $this->context->requestId());
        } catch (AdminLockoutException $exception) {
            return ApiResponse::error(
                message: $exception->getMessage(),
                status: Response::HTTP_CONFLICT,
                requestId: $this->context->requestId(),
            );
        }

        return ApiResponse::noContent($this->context->requestId());
    }

    /**
     * @return array{id: int, name: string, email: string, is_active: bool, created_at: ?string, updated_at: ?string}
     */
    private function serializeUser(UserEntity $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'is_active' => $user->isActive,
            'created_at' => $user->createdAt,
            'updated_at' => $user->updatedAt,
        ];
    }
}
