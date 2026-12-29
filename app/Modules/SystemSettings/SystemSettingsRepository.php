<?php

declare(strict_types=1);

namespace App\Modules\SystemSettings;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Larapix\Core\Database\DatabaseManager;

/**
 * Eloquent-backed persistence for `system.system_settings`.
 *
 * Acquires row locks (`FOR UPDATE`) during upserts so concurrent writers never lose
 * revision increments and encrypted settings preserve their encryption flag atomically.
 * Returns raw persisted arrays so encrypted values remain ciphertext when cached.
 */
final class SystemSettingsRepository
{
    public function __construct(
        private readonly DatabaseManager $database,
    ) {}

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function paginateRaw(int $limit = 20, int $offset = 0, ?string $group = null, ?bool $isPublic = null): array
    {
        $this->database->boot();

        $query = SystemSettingModel::query();

        if ($group !== null && trim($group) !== '') {
            $query->where('group', strtolower(trim($group)));
        }

        if ($isPublic !== null) {
            $query->where('is_public', $isPublic);
        }

        $total = $query->count();

        /** @var list<SystemSettingModel> $models */
        $models = $query
            ->orderBy('group', 'asc')
            ->orderBy('key', 'asc')
            ->limit(max(1, $limit))
            ->offset(max(0, $offset))
            ->get()
            ->all();

        return [
            'items' => array_map($this->extractRaw(...), $models),
            'total' => $total,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPublicRaw(): array
    {
        $this->database->boot();

        /** @var list<SystemSettingModel> $models */
        $models = SystemSettingModel::query()
            ->where('is_public', true)
            ->where('is_encrypted', false)
            ->orderBy('group', 'asc')
            ->orderBy('key', 'asc')
            ->get()
            ->all();

        return array_map($this->extractRaw(...), $models);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findRaw(string $group, string $key): ?array
    {
        $this->database->boot();

        $model = SystemSettingModel::query()
            ->where('group', $group)
            ->where('key', $key)
            ->first();

        return $model instanceof SystemSettingModel ? $this->extractRaw($model) : null;
    }

    /**
     * Creates or updates a system setting with row-level locking (`FOR UPDATE`) and
     * savepoint unique-constraint retry for concurrent first-time inserts.
     *
     * Preserves existing `is_encrypted` / `is_public` flags when omitted (`null`) and
     * refuses silent encryption downgrades unless `$allowEncryptionDowngrade` is true.
     *
     * @param  Closure(string): string  $encryptCallback
     * @return array<string, mixed>
     */
    public function upsertLockedRaw(
        string $group,
        string $key,
        ?string $serializedValue,
        SystemSettingType $valueType,
        ?string $description,
        bool $descriptionProvided,
        ?bool $isPublic,
        ?bool $isEncrypted,
        bool $allowEncryptionDowngrade,
        ?string $updatedBy,
        Closure $encryptCallback,
    ): array {
        $this->database->boot();
        $connection = $this->database->connection();

        $attempt = 0;

        while (true) {
            $model = $this->findForUpdate($group, $key);
            $isUpdate = $model instanceof SystemSettingModel;

            $effectiveEncrypted = $isEncrypted ?? ($isUpdate ? (bool) $model->is_encrypted : false);
            $effectivePublic = $isPublic ?? ($isUpdate ? (bool) $model->is_public : false);

            if ($isUpdate && (bool) $model->is_encrypted && ! $effectiveEncrypted && ! $allowEncryptionDowngrade) {
                throw SystemSettingsException::cannotDowngradeEncryption($group, $key);
            }

            if ($effectivePublic && $effectiveEncrypted) {
                throw SystemSettingsException::encryptedCannotBePublic($group, $key);
            }

            $plainPayload = $effectiveEncrypted ? null : $serializedValue;
            $encryptedPayload = $effectiveEncrypted && $serializedValue !== null
                ? $encryptCallback($serializedValue)
                : null;

            if ($isUpdate) {
                $model->revision = ((int) $model->revision) + 1;

                if ($descriptionProvided) {
                    $model->description = $description;
                }

                $model->value = $plainPayload;
                $model->encrypted_value = $encryptedPayload;
                $model->value_type = $valueType->value;
                $model->is_public = $effectivePublic;
                $model->is_encrypted = $effectiveEncrypted;
                $model->updated_by = $updatedBy;
                $model->save();

                return $this->extractRaw($model);
            }

            try {
                /** @var SystemSettingModel $created */
                $created = $connection->transaction(static function () use (
                    $group,
                    $key,
                    $plainPayload,
                    $encryptedPayload,
                    $valueType,
                    $description,
                    $effectivePublic,
                    $effectiveEncrypted,
                    $updatedBy,
                ): SystemSettingModel {
                    $fresh = new SystemSettingModel();
                    $fresh->group = $group;
                    $fresh->key = $key;
                    $fresh->value = $plainPayload;
                    $fresh->encrypted_value = $encryptedPayload;
                    $fresh->value_type = $valueType->value;
                    $fresh->description = $description;
                    $fresh->is_public = $effectivePublic;
                    $fresh->is_encrypted = $effectiveEncrypted;
                    $fresh->revision = 1;
                    $fresh->updated_by = $updatedBy;
                    $fresh->save();

                    return $fresh;
                });

                return $this->extractRaw($created);
            } catch (QueryException $exception) {
                if ($attempt === 0 && $this->isUniqueConstraintViolation($exception)) {
                    // Concurrent first-time insert won the race; retry once to lock and update cleanly.
                    $attempt++;

                    continue;
                }

                throw $exception;
            }
        }
    }

    public function delete(string $group, string $key): void
    {
        $this->database->boot();

        $model = $this->findForUpdate($group, $key);

        if (! $model instanceof SystemSettingModel) {
            throw SystemSettingsException::notFound($group, $key);
        }

        $model->delete();
    }

    private function findForUpdate(string $group, string $key): ?SystemSettingModel
    {
        $query = SystemSettingModel::query()
            ->where('group', $group)
            ->where('key', $key);

        $driver = strtolower($this->database->connection()->getDriverName());

        if (in_array($driver, ['pgsql', 'mysql', 'mariadb', 'sqlsrv'], true)) {
            $query->lockForUpdate();
        }

        $model = $query->first();

        return $model instanceof SystemSettingModel ? $model : null;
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

    /**
     * @return array<string, mixed>
     */
    private function extractRaw(SystemSettingModel $model): array
    {
        $createdAt = $model->getAttribute('created_at');
        $updatedAt = $model->getAttribute('updated_at');

        return [
            'id' => (int) $model->id,
            'group' => (string) $model->group,
            'key' => (string) $model->key,
            'value' => is_string($model->value) ? $model->value : null,
            'encrypted_value' => is_string($model->encrypted_value) ? $model->encrypted_value : null,
            'value_type' => (string) $model->value_type,
            'description' => is_string($model->description) ? $model->description : null,
            'is_public' => (bool) $model->is_public,
            'is_encrypted' => (bool) $model->is_encrypted,
            'revision' => (int) $model->revision,
            'updated_by' => is_string($model->updated_by) ? $model->updated_by : null,
            'created_at' => $createdAt !== null ? (string) $createdAt : null,
            'updated_at' => $updatedAt !== null ? (string) $updatedAt : null,
        ];
    }
}
