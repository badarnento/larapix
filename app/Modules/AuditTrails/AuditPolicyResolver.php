<?php

declare(strict_types=1);

namespace App\Modules\AuditTrails;

use Illuminate\Database\Eloquent\Model;
use Larapix\Core\Module\ModuleManager;
use Larapix\Core\Module\ModuleManifest;
use ReflectionClass;

/**
 * Resolves any Eloquent model instance to its owning enabled ModuleManifest
 * automatically via source-path prefix matching — requiring no global entity map,
 * traits, interfaces, or per-model observer registration.
 */
final class AuditPolicyResolver
{
    /** @var array<class-string, ModuleManifest|false> */
    private array $ownerCache = [];

    /** @var list<array{prefix: string, manifest: ModuleManifest}>|null */
    private ?array $moduleIndex = null;

    public function __construct(
        private readonly ModuleManager $modules,
        private readonly AuditTableResolver $tables,
    ) {}

    /**
     * Returns the owning ModuleManifest if auditing is enabled for this model and event,
     * or null when the module is disabled, unaudited, excluded, or belongs to AuditTrails itself.
     */
    public function resolveFor(Model $model, string $event): ?ModuleManifest
    {
        if ($this->tables->isOwnTable($model->getTable())) {
            return null;
        }

        $manifest = $this->resolveOwningModule($model::class);

        if ($manifest === null || ! $manifest->allowsAuditEvent($event)) {
            return null;
        }

        return $manifest;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function resolveOwningModule(string $modelClass): ?ModuleManifest
    {
        if (array_key_exists($modelClass, $this->ownerCache)) {
            $cached = $this->ownerCache[$modelClass];

            return $cached instanceof ModuleManifest ? $cached : null;
        }

        $reflection = new ReflectionClass($modelClass);
        $fileName = $reflection->getFileName();

        if (! is_string($fileName)) {
            $this->ownerCache[$modelClass] = false;

            return null;
        }

        $canonicalFile = $this->canonicalPath($fileName);

        foreach ($this->index() as $entry) {
            if (str_starts_with($canonicalFile, $entry['prefix'])) {
                $manifest = $entry['manifest'];

                // Never audit AuditTrails' own classes even if misconfigured
                if ($manifest->name === 'audit_trails') {
                    $this->ownerCache[$modelClass] = false;

                    return null;
                }

                $this->ownerCache[$modelClass] = $manifest;

                return $manifest;
            }
        }

        $this->ownerCache[$modelClass] = false;

        return null;
    }

    /**
     * @return list<array{prefix: string, manifest: ModuleManifest}>
     */
    private function index(): array
    {
        if ($this->moduleIndex !== null) {
            return $this->moduleIndex;
        }

        $entries = [];

        foreach ($this->modules->enabled() as $manifest) {
            $base = $this->canonicalPath($manifest->basePath);

            if ($base === '') {
                continue;
            }

            $entries[] = [
                'prefix' => rtrim($base, '/') . '/',
                'manifest' => $manifest,
            ];
        }

        // Longest prefix first so nested paths match the most specific module deterministically
        usort(
            $entries,
            static fn(array $a, array $b): int => strlen($b['prefix']) <=> strlen($a['prefix']),
        );

        $this->moduleIndex = $entries;

        return $this->moduleIndex;
    }

    private function canonicalPath(string $path): string
    {
        $real = realpath($path);
        $resolved = $real !== false ? $real : $path;

        return str_replace('\\', '/', $resolved);
    }
}
