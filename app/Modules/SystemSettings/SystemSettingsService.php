<?php

declare(strict_types=1);

namespace App\Modules\SystemSettings;

use Larapix\Core\Contracts\EncrypterInterface;
use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Http\RequestContext;

/**
 * Dynamic runtime/business settings service with strict type validation,
 * optional AES-256 encryption (preserving encryption on updates unless explicitly
 * downgraded), bootstrap-secret blocklist, row-locked revisions, transactional
 * AuditTrails integration, and post-commit cross-worker cache invalidation.
 */
final class SystemSettingsService
{
    private const GROUP_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    private const KEY_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,119}$/';

    /**
     * Reserved bootstrap/infrastructure keys that must NEVER be stored in database settings.
     *
     * @var list<string>
     */
    private const FORBIDDEN_KEYS = [
        'app_key',
        'jwt_secret',
        'db_password',
        'database_password',
        'db_username',
        'database_username',
        'db_host',
        'database_host',
        'db_dsn',
        'database_url',
        'redis_password',
        'redis_url',
        'redis_host',
        'api_keys',
        'api_key',
        'auth_turnstile_secret',
        'turnstile_secret',
        'aws_secret_access_key',
        'aws_access_key_id',
        's3_secret',
        's3_secret_key',
        'private_key',
        'encryption_key',
    ];

    public function __construct(
        private readonly SystemSettingsRepository $repository,
        private readonly SystemSettingsCache $cache,
        private readonly EncrypterInterface $encrypter,
        private readonly DatabaseManager $database,
        private readonly RequestContext $context,
    ) {}

    /**
     * Retrieves the typed runtime value of a setting (decrypting in memory if encrypted),
     * or returns `$default` when the setting does not exist.
     */
    public function get(string $group, string $key, mixed $default = null): mixed
    {
        $record = $this->find($group, $key, decrypt: true);

        return $record !== null ? $record->value : $default;
    }

    /**
     * Finds a setting record; set `$decrypt = true` for internal runtime consumption,
     * or keep `$decrypt = false` for administrative API views (encrypted values stay masked).
     */
    public function find(string $group, string $key, bool $decrypt = false): ?SystemSettingRecord
    {
        $normalizedGroup = $this->normalizeGroup($group);
        $normalizedKey = $this->normalizeKey($key);

        // Bypass shared cache inside an active DB transaction so uncommitted writes never leak across requests.
        if ($this->database->inTransaction()) {
            $raw = $this->repository->findRaw($normalizedGroup, $normalizedKey);

            return $raw !== null ? $this->hydrate($raw, $decrypt) : null;
        }

        $raw = $this->cache->rememberItem(
            $normalizedGroup,
            $normalizedKey,
            fn(): ?array => $this->repository->findRaw($normalizedGroup, $normalizedKey),
        );

        return $raw !== null ? $this->hydrate($raw, $decrypt) : null;
    }

    public function getOrFail(string $group, string $key, bool $decrypt = false): SystemSettingRecord
    {
        $normalizedGroup = $this->normalizeGroup($group);
        $normalizedKey = $this->normalizeKey($key);

        return $this->find($normalizedGroup, $normalizedKey, $decrypt)
            ?? throw SystemSettingsException::notFound($normalizedGroup, $normalizedKey);
    }

    /**
     * @return array{items: list<SystemSettingRecord>, total: int}
     */
    public function paginate(int $limit = 20, int $offset = 0, ?string $group = null, ?bool $isPublic = null): array
    {
        $normalizedGroup = $group !== null && trim($group) !== '' ? $this->normalizeGroup($group) : null;
        $result = $this->repository->paginateRaw($limit, $offset, $normalizedGroup, $isPublic);

        return [
            'items' => array_map(
                fn(array $raw): SystemSettingRecord => $this->hydrate($raw, decrypt: false),
                $result['items'],
            ),
            'total' => $result['total'],
        ];
    }

    /**
     * Reads public, non-encrypted settings directly from the database so revoking
     * `is_public` takes effect immediately with zero stale-cache exposure window.
     *
     * @return list<SystemSettingRecord>
     */
    public function listPublic(): array
    {
        $rows = $this->repository->listPublicRaw();
        $records = [];

        foreach ($rows as $raw) {
            if ((bool) ($raw['is_public'] ?? false) !== true || (bool) ($raw['is_encrypted'] ?? false) === true) {
                continue;
            }

            $records[] = $this->hydrate($raw, decrypt: false);
        }

        return $records;
    }

    /**
     * Creates or updates a dynamic setting inside a row-locked transaction.
     *
     * When updating an existing record, omitting `$isEncrypted` or `$isPublic` (`null`)
     * preserves the existing setting's encryption and visibility flags. Downgrading an
     * encrypted setting to plaintext requires `$isEncrypted = false` AND `$allowEncryptionDowngrade = true`.
     */
    public function set(
        string $group,
        string $key,
        mixed $value,
        SystemSettingType|string $type = SystemSettingType::String,
        ?string $description = null,
        bool $descriptionProvided = false,
        ?bool $isPublic = null,
        ?bool $isEncrypted = null,
        ?string $updatedBy = null,
        bool $allowCliStringCoercion = false,
        bool $allowEncryptionDowngrade = false,
    ): SystemSettingRecord {
        // Check blocklist BEFORE lowercasing so camelCase boundaries (e.g. appKey, jwtSecret) are canonicalized accurately
        $this->assertNotBootstrapSecret($group, $key);

        $normalizedGroup = $this->normalizeGroup($group);
        $normalizedKey = $this->normalizeKey($key);
        $this->assertNotBootstrapSecret($normalizedGroup, $normalizedKey);

        if ($isPublic === true && $isEncrypted === true) {
            throw SystemSettingsException::encryptedCannotBePublic($normalizedGroup, $normalizedKey);
        }

        $settingType = $type instanceof SystemSettingType ? $type : SystemSettingType::parse($type);
        $serialized = $settingType->validateAndSerialize($value, $allowCliStringCoercion);
        $actor = $updatedBy ?? $this->resolveCurrentActor();

        $raw = $this->database->transaction(function () use (
            $normalizedGroup,
            $normalizedKey,
            $serialized,
            $settingType,
            $description,
            $descriptionProvided,
            $isPublic,
            $isEncrypted,
            $allowEncryptionDowngrade,
            $actor,
        ): array {
            $persisted = $this->repository->upsertLockedRaw(
                group: $normalizedGroup,
                key: $normalizedKey,
                serializedValue: $serialized,
                valueType: $settingType,
                description: $description !== null ? trim($description) : null,
                descriptionProvided: $descriptionProvided,
                isPublic: $isPublic,
                isEncrypted: $isEncrypted,
                allowEncryptionDowngrade: $allowEncryptionDowngrade,
                updatedBy: $actor,
                encryptCallback: fn(string $plain): string => $this->encrypter->encrypt($plain),
            );

            $this->database->afterCommit(fn() => $this->cache->forgetItem($normalizedGroup, $normalizedKey));

            return $persisted;
        });

        return $this->hydrate($raw, decrypt: false);
    }

    public function delete(string $group, string $key): void
    {
        $normalizedGroup = $this->normalizeGroup($group);
        $normalizedKey = $this->normalizeKey($key);

        $this->database->transaction(function () use ($normalizedGroup, $normalizedKey): void {
            $this->repository->delete($normalizedGroup, $normalizedKey);
            $this->database->afterCommit(fn() => $this->cache->forgetItem($normalizedGroup, $normalizedKey));
        });
    }

    public function clearCache(?string $group = null, ?string $key = null): void
    {
        $hasGroup = $group !== null && trim($group) !== '';
        $hasKey = $key !== null && trim($key) !== '';

        if ($hasGroup !== $hasKey) {
            throw SystemSettingsException::invalidCacheClearOptions();
        }

        if ($hasGroup) {
            $this->cache->forgetItem($this->normalizeGroup((string) $group), $this->normalizeKey((string) $key));

            return;
        }

        $this->cache->invalidateAll();
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function hydrate(array $raw, bool $decrypt): SystemSettingRecord
    {
        $type = SystemSettingType::tryFrom(is_string($raw['value_type'] ?? null) ? $raw['value_type'] : 'string')
            ?? SystemSettingType::String;
        $isEncrypted = (bool) ($raw['is_encrypted'] ?? false);

        $resolvedValue = null;

        if ($isEncrypted) {
            if ($decrypt) {
                $cipher = is_string($raw['encrypted_value'] ?? null) ? $raw['encrypted_value'] : null;
                $decrypted = $cipher !== null ? $this->encrypter->decrypt($cipher) : null;
                $resolvedValue = $type->deserialize($decrypted);
            } else {
                $resolvedValue = SystemSettingRecord::MASKED_VALUE;
            }
        } else {
            $plain = is_string($raw['value'] ?? null) ? $raw['value'] : null;
            $resolvedValue = $type->deserialize($plain);
        }

        return new SystemSettingRecord(
            id: is_numeric($raw['id'] ?? null) ? (int) $raw['id'] : 0,
            group: is_string($raw['group'] ?? null) ? $raw['group'] : '',
            key: is_string($raw['key'] ?? null) ? $raw['key'] : '',
            value: $resolvedValue,
            valueType: $type,
            description: is_string($raw['description'] ?? null) ? $raw['description'] : null,
            isPublic: (bool) ($raw['is_public'] ?? false),
            isEncrypted: $isEncrypted,
            revision: is_numeric($raw['revision'] ?? null) ? (int) $raw['revision'] : 1,
            updatedBy: is_string($raw['updated_by'] ?? null) ? $raw['updated_by'] : null,
            createdAt: is_string($raw['created_at'] ?? null) ? $raw['created_at'] : null,
            updatedAt: is_string($raw['updated_at'] ?? null) ? $raw['updated_at'] : null,
        );
    }

    private function normalizeGroup(string $group): string
    {
        $normalized = strtolower(trim($group));

        if (preg_match(self::GROUP_PATTERN, $normalized) !== 1) {
            throw SystemSettingsException::invalidIdentifier('group', $group);
        }

        return $normalized;
    }

    private function normalizeKey(string $key): string
    {
        $normalized = strtolower(trim($key));

        if (preg_match(self::KEY_PATTERN, $normalized) !== 1) {
            throw SystemSettingsException::invalidIdentifier('key', $key);
        }

        return $normalized;
    }

    private function assertNotBootstrapSecret(string $group, string $key): void
    {
        $canonicalKey = $this->canonicalizeSecretToken($key);
        $canonicalCompound = $this->canonicalizeSecretToken($group . '_' . $key);
        $compactKey = str_replace('_', '', $canonicalKey);
        $compactCompound = str_replace('_', '', $canonicalCompound);

        foreach (self::FORBIDDEN_KEYS as $forbidden) {
            $compactForbidden = str_replace('_', '', $forbidden);

            if (
                $canonicalKey === $forbidden
                || $canonicalCompound === $forbidden
                || $compactKey === $compactForbidden
                || $compactCompound === $compactForbidden
            ) {
                throw SystemSettingsException::forbiddenBootstrapKey(strtolower(trim($group)), strtolower(trim($key)));
            }
        }
    }

    private function canonicalizeSecretToken(string $raw): string
    {
        $splitAcronym = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', trim($raw)) ?? $raw;
        $splitCamel = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $splitAcronym) ?? $splitAcronym;
        $collapsed = preg_replace('/[^a-zA-Z0-9]+/', '_', $splitCamel) ?? $splitCamel;

        return strtolower(trim($collapsed, '_'));
    }

    private function resolveCurrentActor(): string
    {
        $user = $this->context->user();

        if ($user !== null) {
            return (string) $user->getAuthIdentifier();
        }

        return 'system';
    }
}
