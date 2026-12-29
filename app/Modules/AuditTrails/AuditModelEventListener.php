<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails;

use Illuminate\Database\Eloquent\Model;
use Larapix\Core\Http\RequestContext;
use Larapix\Core\Module\ModuleManifest;
use RuntimeException;
use WeakMap;

/**
 * Automatic Eloquent lifecycle listener wired via priority-prepended wildcards
 * by AuditTrailsServiceProvider.
 *
 * Pre-mutation hooks (`saving`, `creating`, `updating`, `deleting`, `restoring`) enforce:
 *  1. Transactional Outbox atomicity BEFORE any observer can halt or business SQL executes.
 *  2. Connection consistency (resolving `default` alias to the real default connection name).
 *  3. Primary-key safety (refusing sensitive/excluded primary keys without safe `auditEntityId()`).
 *  4. Accurate pre-delete and pre-restore snapshots with stale-snapshot cleanup even if `saving`
 *     or `restoring` cancels a restore before `updating` fires.
 */
final class AuditModelEventListener
{
    /** @var WeakMap<Model, array<string, mixed>> */
    private WeakMap $preDeleteSnapshots;

    /** @var WeakMap<Model, array{before: array<string, mixed>, saving_seen: bool, updating_seen: bool}> */
    private WeakMap $preRestoreSnapshots;

    public function __construct(
        private readonly AuditPolicyResolver $policy,
        private readonly AuditAttributeSanitizer $sanitizer,
        private readonly AuditOutboxWriter $outbox,
        private readonly RequestContext $context,
        private readonly bool $requireTransaction = true,
        private readonly ?string $expectedConnectionName = null,
        private readonly string $defaultConnectionName = 'pgsql',
    ) {
        /** @var WeakMap<Model, array<string, mixed>> $deleteMap */
        $deleteMap = new WeakMap();
        $this->preDeleteSnapshots = $deleteMap;

        /** @var WeakMap<Model, array{before: array<string, mixed>, saving_seen: bool, updating_seen: bool}> $restoreMap */
        $restoreMap = new WeakMap();
        $this->preRestoreSnapshots = $restoreMap;
    }

    /**
     * Tracks the single `save()` call initiated by `SoftDeletes::restore()`.
     * If a previous restore's `save()` was cancelled in `saving` (before `updating`),
     * `saving_seen` is already `true` and the stale snapshot is discarded immediately
     * so subsequent normal updates on the same instance are never suppressed.
     */
    public function handleSaving(Model $model): void
    {
        if (! isset($this->preRestoreSnapshots[$model])) {
            return;
        }

        $state = $this->preRestoreSnapshots[$model];

        if (! $state['saving_seen'] && $this->isActiveRestoreSave($model, $state['before'])) {
            $this->preRestoreSnapshots[$model] = [
                'before' => $state['before'],
                'saving_seen' => true,
                'updating_seen' => $state['updating_seen'],
            ];

            return;
        }

        // Either a previous restore was cancelled during `saving`/`updating`/`restoring`
        // or this is a new unrelated save() on the same instance: drop stale snapshot.
        unset($this->preRestoreSnapshots[$model]);
    }

    public function handleBeforeMutation(string $event, Model $model): void
    {
        if ($event === 'restored') {
            $manifest = $this->policy->resolveFor($model, 'restored')
                ?? $this->policy->resolveFor($model, 'updated');

            if ($manifest === null) {
                return;
            }

            $this->assertWritePreconditions($manifest, $model, 'restored');
            $this->preRestoreSnapshots[$model] = [
                'before' => $model->getRawOriginal(),
                'saving_seen' => false,
                'updating_seen' => false,
            ];

            return;
        }

        if ($event === 'updated' && isset($this->preRestoreSnapshots[$model])) {
            $state = $this->preRestoreSnapshots[$model];

            if (! $state['updating_seen'] && $this->isActiveRestoreSave($model, $state['before'])) {
                $this->preRestoreSnapshots[$model] = [
                    'before' => $state['before'],
                    'saving_seen' => true,
                    'updating_seen' => true,
                ];

                return;
            }

            unset($this->preRestoreSnapshots[$model]);
        }

        if ($event === 'deleted') {
            unset($this->preRestoreSnapshots[$model]);
        }

        $manifest = $this->policy->resolveFor($model, $event);

        if ($manifest === null) {
            return;
        }

        $this->assertWritePreconditions($manifest, $model, $event);

        if ($event === 'deleted') {
            $this->preDeleteSnapshots[$model] = $model->getRawOriginal();
        }
    }

    public function handleModelEvent(string $event, Model $model): void
    {
        if ($event === 'updated' && isset($this->preRestoreSnapshots[$model])) {
            $state = $this->preRestoreSnapshots[$model];

            if ($state['updating_seen'] && $this->isActiveRestoreSave($model, $state['before'])) {
                return;
            }

            unset($this->preRestoreSnapshots[$model]);
        }

        $manifest = $this->policy->resolveFor($model, $event);

        if ($manifest === null) {
            if ($event === 'deleted') {
                unset($this->preDeleteSnapshots[$model]);
            } elseif ($event === 'restored') {
                unset($this->preRestoreSnapshots[$model]);
            }

            return;
        }

        $jsonCastKeys = $this->resolveJsonCastKeys($model);
        $oldValues = [];
        $newValues = [];

        if ($event === 'created') {
            $newValues = $this->sanitizer->sanitizeAttributes(
                $model->getAttributes(),
                $manifest->auditExclude,
                $jsonCastKeys,
            );

            if ($newValues === []) {
                return;
            }
        } elseif ($event === 'updated') {
            $diff = $this->sanitizer->extractChangedPair(
                original: $model->getRawOriginal(),
                changes: $model->getChanges(),
                moduleExclusions: $manifest->auditExclude,
                jsonCastKeys: $jsonCastKeys,
            );
            $oldValues = $diff['old'];
            $newValues = $diff['new'];

            if ($oldValues === [] && $newValues === []) {
                return;
            }
        } elseif ($event === 'deleted') {
            $before = $this->preDeleteSnapshots[$model] ?? $model->getRawOriginal();
            unset($this->preDeleteSnapshots[$model]);

            $oldValues = $this->sanitizer->sanitizeAttributes(
                $before,
                $manifest->auditExclude,
                $jsonCastKeys,
            );

            if ($oldValues === []) {
                return;
            }
        } elseif ($event === 'restored') {
            $before = isset($this->preRestoreSnapshots[$model])
                ? $this->preRestoreSnapshots[$model]['before']
                : $model->getRawOriginal();
            unset($this->preRestoreSnapshots[$model]);

            $diff = $this->sanitizer->extractChangedPair(
                original: $before,
                changes: $model->getAttributes(),
                moduleExclusions: $manifest->auditExclude,
                jsonCastKeys: $jsonCastKeys,
            );

            $deletedAtColumn = method_exists($model, 'getDeletedAtColumn')
                ? (string) $model->getDeletedAtColumn()
                : 'deleted_at';

            if (! array_key_exists($deletedAtColumn, $diff['new'])) {
                $oldDeletedAt = $before[$deletedAtColumn] ?? null;
                $restoredCol = $this->sanitizer->sanitizeAttributes(
                    [$deletedAtColumn => $oldDeletedAt],
                    $manifest->auditExclude,
                    $jsonCastKeys,
                );
                if ($restoredCol !== []) {
                    $diff['old'][$deletedAtColumn] = $restoredCol[$deletedAtColumn];
                    $diff['new'][$deletedAtColumn] = null;
                }
            }

            $oldValues = $diff['old'];
            $newValues = $diff['new'];

            if ($oldValues === [] && $newValues === []) {
                return;
            }
        } else {
            return;
        }

        $entityId = $this->resolveEntityId($model, $manifest);

        if ($entityId === '') {
            return;
        }

        $user = $this->context->user();
        $actorType = $user !== null ? 'user' : 'system';
        $actorId = $user !== null ? (string) $user->getAuthIdentifier() : null;

        $this->outbox->enqueue(
            connection: $model->getConnection(),
            module: $manifest->name,
            entityType: $model::class,
            entityId: $entityId,
            event: $event,
            oldValues: $oldValues,
            newValues: $newValues,
            actorType: $actorType,
            actorId: $actorId,
            requestId: $this->context->requestId(),
            ipAddress: $this->context->ipAddress(),
            userAgent: $this->context->userAgent(),
        );
    }

    private function assertWritePreconditions(ModuleManifest $manifest, Model $model, string $event): void
    {
        $connection = $model->getConnection();

        if ($this->requireTransaction && $connection->transactionLevel() === 0) {
            throw AuditTransactionRequiredException::forMutation($manifest->name, $model::class, $event);
        }

        if ($this->expectedConnectionName !== null) {
            $rawName = $connection->getName();
            $resolvedConnectionName = (! is_string($rawName) || $rawName === '' || $rawName === 'default')
                ? $this->defaultConnectionName
                : $rawName;

            if ($resolvedConnectionName !== $this->expectedConnectionName) {
                throw new RuntimeException(sprintf(
                    'Audited model %s (module "%s") uses database connection "%s", which does not match audit connection "%s". Configure AUDIT_DB_CONNECTION or run an audit worker for that connection.',
                    $model::class,
                    $manifest->name,
                    $resolvedConnectionName,
                    $this->expectedConnectionName,
                ));
            }
        }

        $keyName = $model->getKeyName();

        if ($this->sanitizer->isExcludedAttribute($keyName, $manifest->auditExclude) && ! method_exists($model, 'auditEntityId')) {
            throw new RuntimeException(sprintf(
                'Audited model %s (module "%s") uses excluded/sensitive primary key "%s". Define a safe non-sensitive auditEntityId(): string method or use a non-sensitive primary key.',
                $model::class,
                $manifest->name,
                $keyName,
            ));
        }
    }

    private function resolveEntityId(Model $model, ModuleManifest $manifest): string
    {
        $keyName = $model->getKeyName();

        if ($this->sanitizer->isExcludedAttribute($keyName, $manifest->auditExclude)) {
            if (! method_exists($model, 'auditEntityId')) {
                throw new RuntimeException(sprintf(
                    'Audited model %s (module "%s") uses excluded/sensitive primary key "%s" without a safe auditEntityId(): string method.',
                    $model::class,
                    $manifest->name,
                    $keyName,
                ));
            }

            /** @var mixed $safeId */
            $safeId = $model->auditEntityId();

            if (! is_scalar($safeId)) {
                throw new RuntimeException(sprintf(
                    'Audited model %s::auditEntityId() must return a non-empty scalar identifier.',
                    $model::class,
                ));
            }

            $sanitized = $this->sanitizer->sanitizeText((string) $safeId, 64);

            if ($sanitized === null) {
                throw new RuntimeException(sprintf(
                    'Audited model %s::auditEntityId() returned an empty identifier.',
                    $model::class,
                ));
            }

            return $sanitized;
        }

        $rawKey = $model->getKey();

        if (! is_scalar($rawKey)) {
            return '';
        }

        return $this->sanitizer->sanitizeText((string) $rawKey, 64) ?? '';
    }

    /**
     * Identifies model attributes configured with JSON/array/object/collection casts.
     *
     * @return list<string>
     */
    private function resolveJsonCastKeys(Model $model): array
    {
        $keys = [];

        foreach ($model->getCasts() as $attribute => $cast) {
            if (! is_string($cast)) {
                continue;
            }

            $normalized = strtolower(trim($cast));
            $base = explode(':', $normalized, 2)[0];

            if (
                in_array($base, ['array', 'json', 'object', 'collection'], true)
                || str_contains($normalized, 'array')
                || str_contains($normalized, 'json')
                || str_contains($normalized, 'collection')
                || str_contains($normalized, 'object')
            ) {
                $keys[] = $attribute;
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $before
     */
    private function isActiveRestoreSave(Model $model, array $before): bool
    {
        $deletedAtColumn = method_exists($model, 'getDeletedAtColumn')
            ? (string) $model->getDeletedAtColumn()
            : 'deleted_at';

        $beforeDeletedAt = $before[$deletedAtColumn] ?? null;

        return $beforeDeletedAt !== null && $model->getAttribute($deletedAtColumn) === null;
    }
}
