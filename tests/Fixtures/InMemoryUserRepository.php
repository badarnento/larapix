<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Modules\Auth\UserCredentials;
use App\Modules\Auth\UserCredentialsProviderInterface;
use App\Modules\User\EmailAlreadyTakenException;
use App\Modules\User\UserEntity;
use App\Modules\User\UserRepositoryInterface;
use DateTimeImmutable;
use DateTimeInterface;

final class InMemoryUserRepository implements UserCredentialsProviderInterface, UserRepositoryInterface
{
    private int $nextId = 1;

    public int $findByIdCalls = 0;

    public int $findByEmailCalls = 0;

    public int $updateCalls = 0;

    /**
     * @var array<int, array{id: int, name: string, email: string, password: string, is_active: bool, created_at: string, updated_at: string}>
     */
    private array $rows = [];

    public function findById(int $id): ?UserEntity
    {
        $this->findByIdCalls++;

        return isset($this->rows[$id]) ? $this->toEntity($this->rows[$id]) : null;
    }

    public function findByEmail(string $email): ?UserEntity
    {
        $this->findByEmailCalls++;

        foreach ($this->rows as $row) {
            if ($row['email'] === $email) {
                return $this->toEntity($row);
            }
        }

        return null;
    }

    public function list(int $limit = 50, int $offset = 0): array
    {
        $slice = array_slice(array_values($this->rows), $offset, $limit);

        return array_map($this->toEntity(...), $slice);
    }

    public function count(): int
    {
        return count($this->rows);
    }

    public function create(string $name, string $email, string $passwordHash, bool $isActive = true): UserEntity
    {
        foreach ($this->rows as $row) {
            if ($row['email'] === $email) {
                throw EmailAlreadyTakenException::forEmail($email);
            }
        }

        $id = $this->nextId++;
        $now = (new DateTimeImmutable())->format(DateTimeInterface::ATOM);

        $this->rows[$id] = [
            'id' => $id,
            'name' => $name,
            'email' => $email,
            'password' => $passwordHash,
            'is_active' => $isActive,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        return $this->toEntity($this->rows[$id]);
    }

    public function update(int $id, ?string $name = null, ?string $email = null, ?bool $isActive = null): ?UserEntity
    {
        $this->updateCalls++;

        if (! isset($this->rows[$id])) {
            return null;
        }

        if ($email !== null && $email !== $this->rows[$id]['email']) {
            foreach ($this->rows as $otherId => $row) {
                if ($otherId !== $id && $row['email'] === $email) {
                    throw EmailAlreadyTakenException::forEmail($email);
                }
            }

            $this->rows[$id]['email'] = $email;
        }

        if ($name !== null) {
            $this->rows[$id]['name'] = $name;
        }

        if ($isActive !== null) {
            $this->rows[$id]['is_active'] = $isActive;
        }

        $this->rows[$id]['updated_at'] = (new DateTimeImmutable())->format(DateTimeInterface::ATOM);

        return $this->toEntity($this->rows[$id]);
    }

    public function delete(int $id): bool
    {
        if (! isset($this->rows[$id])) {
            return false;
        }

        unset($this->rows[$id]);

        return true;
    }

    public function findCredentialsByEmail(string $email): ?UserCredentials
    {
        foreach ($this->rows as $row) {
            if ($row['email'] === $email) {
                return $this->toCredentials($row);
            }
        }

        return null;
    }

    public function findCredentialsById(int|string $id): ?UserCredentials
    {
        $intId = (int) $id;

        return isset($this->rows[$intId]) ? $this->toCredentials($this->rows[$intId]) : null;
    }

    public function updatePasswordHash(int|string $id, string $passwordHash): bool
    {
        $intId = (int) $id;

        if (! isset($this->rows[$intId])) {
            return false;
        }

        $this->rows[$intId]['password'] = $passwordHash;
        $this->rows[$intId]['updated_at'] = (new DateTimeImmutable())->format(DateTimeInterface::ATOM);

        return true;
    }

    /**
     * @param  array{id: int, name: string, email: string, password: string, is_active: bool, created_at: string, updated_at: string}  $row
     */
    private function toEntity(array $row): UserEntity
    {
        return new UserEntity(
            id: $row['id'],
            name: $row['name'],
            email: $row['email'],
            isActive: $row['is_active'],
            createdAt: $row['created_at'],
            updatedAt: $row['updated_at'],
        );
    }

    /**
     * @param  array{id: int, name: string, email: string, password: string, is_active: bool, created_at: string, updated_at: string}  $row
     */
    private function toCredentials(array $row): UserCredentials
    {
        return new UserCredentials(
            id: $row['id'],
            name: $row['name'],
            email: $row['email'],
            passwordHash: $row['password'],
            isActive: $row['is_active'],
        );
    }
}
