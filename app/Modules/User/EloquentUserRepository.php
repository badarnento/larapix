<?php

declare(strict_types=1);

namespace App\Modules\User;

use App\Modules\Auth\UserCredentials;
use App\Modules\Auth\UserCredentialsProviderInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Larapix\Core\Database\DatabaseManager;

final class EloquentUserRepository implements UserCredentialsProviderInterface, UserRepositoryInterface
{
    public function __construct(
        private readonly DatabaseManager $database,
    ) {}

    public function findById(int $id): ?UserEntity
    {
        $this->database->boot();

        /** @var UserModel|null $model */
        $model = UserModel::query()->find($id);

        return $model !== null ? $this->toEntity($model) : null;
    }

    public function findByEmail(string $email): ?UserEntity
    {
        $this->database->boot();

        /** @var UserModel|null $model */
        $model = UserModel::query()->where('email', $email)->first();

        return $model !== null ? $this->toEntity($model) : null;
    }

    /**
     * @return list<UserEntity>
     */
    public function list(int $limit = 50, int $offset = 0): array
    {
        $this->database->boot();

        /** @var iterable<UserModel> $models */
        $models = UserModel::query()
            ->orderBy('id')
            ->limit($limit)
            ->offset($offset)
            ->get();

        $entities = [];

        foreach ($models as $model) {
            $entities[] = $this->toEntity($model);
        }

        return $entities;
    }

    public function count(): int
    {
        $this->database->boot();

        return UserModel::query()->count();
    }

    public function create(string $name, string $email, string $passwordHash, bool $isActive = true): UserEntity
    {
        $this->database->boot();

        $model = new UserModel();
        $model->name = $name;
        $model->email = $email;
        $model->password = $passwordHash;
        $model->is_active = $isActive;

        try {
            $model->save();
        } catch (QueryException $exception) {
            if ($this->isUniqueConstraintViolation($exception)) {
                throw EmailAlreadyTakenException::forEmail($email);
            }

            throw $exception;
        }

        return $this->toEntity($model);
    }

    public function update(int $id, ?string $name = null, ?string $email = null, ?bool $isActive = null): ?UserEntity
    {
        $this->database->boot();

        /** @var UserModel|null $model */
        $model = UserModel::query()->find($id);

        if ($model === null) {
            return null;
        }

        if ($name !== null) {
            $model->name = $name;
        }

        if ($email !== null && $email !== $model->email) {
            $model->email = $email;
        }

        if ($isActive !== null) {
            $model->is_active = $isActive;
        }

        try {
            $model->save();
        } catch (QueryException $exception) {
            if ($email !== null && $this->isUniqueConstraintViolation($exception)) {
                throw EmailAlreadyTakenException::forEmail($email);
            }

            throw $exception;
        }

        return $this->toEntity($model);
    }

    public function delete(int $id): bool
    {
        $this->database->boot();

        /** @var UserModel|null $model */
        $model = UserModel::query()->find($id);

        if ($model === null) {
            return false;
        }

        return (bool) $model->delete();
    }

    public function findCredentialsByEmail(string $email): ?UserCredentials
    {
        $this->database->boot();

        /** @var UserModel|null $model */
        $model = UserModel::query()->where('email', $email)->first();

        return $model !== null ? $this->toCredentials($model) : null;
    }

    public function findCredentialsById(int|string $id): ?UserCredentials
    {
        $this->database->boot();

        /** @var UserModel|null $model */
        $model = UserModel::query()->find($id);

        return $model !== null ? $this->toCredentials($model) : null;
    }

    public function updatePasswordHash(int|string $id, string $passwordHash): bool
    {
        $this->database->boot();

        return UserModel::query()
            ->whereKey($id)
            ->update(['password' => $passwordHash]) > 0;
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $message = strtolower($exception->getMessage());

        return $sqlState === '23505'
            || ($sqlState === '23000' && (str_contains($message, 'unique') || str_contains($message, 'duplicate')));
    }

    private function toEntity(UserModel $model): UserEntity
    {
        return new UserEntity(
            id: (int) $model->id,
            name: (string) $model->name,
            email: (string) $model->email,
            isActive: (bool) $model->is_active,
            createdAt: $model->created_at?->toAtomString(),
            updatedAt: $model->updated_at?->toAtomString(),
        );
    }

    private function toCredentials(UserModel $model): UserCredentials
    {
        return new UserCredentials(
            id: (int) $model->id,
            name: (string) $model->name,
            email: (string) $model->email,
            passwordHash: (string) $model->password,
            isActive: (bool) $model->is_active,
        );
    }
}
