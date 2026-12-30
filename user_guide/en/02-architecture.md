# 2. Architecture, Lifecycle & Worker Safety

> [← Getting Started](01-getting-started.md) · [Bahasa Indonesia](../id/02-architecture.md) · [Next: Modules & Database →](03-modules-and-database.md)

Larapix follows a pragmatic, lightweight modular architecture: keep simple CRUD modules flat and fast to write, while preserving strict dependency boundaries and persistent-worker safety.

---

## 1. Directory Structure

```text
my-api/
├── app/
│   └── Modules/
│       ├── Health/               # Liveness & readiness probes (enabled)
│       ├── Auth/                 # JWT, RefreshTokens/, Rbac/, Otp/, Http/ (enabled)
│       ├── User/                 # Paginated user CRUD & credential provider (enabled)
│       ├── AuditTrails/          # Opt-in transactional outbox audit logging (enabled)
│       ├── Codebook/             # Shared reference data & lookups (disabled by default)
│       └── SystemSettings/       # Dynamic typed/encrypted settings (disabled by default)
├── artisan                       # CLI entry point (`php artisan`)
├── bootstrap/
│   ├── app.php                   # Composition root
│   ├── providers.php             # Core service providers (Logging, Database, Cache, Security)
│   ├── modules.php               # Registered module manifests
│   ├── extensions.php            # Registered optional extensions
│   └── runtime.php               # HTTP runtime resolver
├── config/                       # app, audit, auth, cache, database, features, http, logging, modules, runtime
├── core/                         # Platform kernel (`Larapix\Core\*`)
│   ├── Application/              # Application, Lifecycle, Container, Config, Env, EventDispatcher, Uuid
│   ├── Console/                  # ConsoleKernel & built-in commands
│   ├── Contracts/                # Stable core interfaces
│   ├── Database/                 # DatabaseManager, SchemaResolver, Migration, MigrationRunner, SeederRunner
│   ├── Extension/                # ExtensionManager & base extension classes
│   ├── Http/                     # HttpKernel, Router, ApiResponse, PageParams, FormRequest, Middleware/
│   ├── Module/                   # ModuleManager, ModuleDiscovery, ModuleDependencyResolver, ModuleManifest
│   ├── Runtime/                  # SingleRequestRuntime, FrankenPhpWorkerRuntime, RuntimeManager, router.php
│   └── Services/                 # CacheManager, RateLimiter stores, LoggerFactory, Security adapters
├── database/
│   ├── migrations/               # Core migrations (schemas, users, RBAC, refresh sessions, OTP, audit tables)
│   └── seeders/                  # Idempotent RBAC roles & permissions seeder
├── docker/                       # Multi-stage Dockerfile + frankenphp/, php-fpm/, nginx/
├── extensions/                   # 4 flat OFF-by-default extensions: Filesystem, Queue, Redis, Scheduler
├── public/                       # Web document root ONLY (`index.php`, `worker.php`)
├── routes/                       # `api.php` (root metadata) & `console.php` (CLI commands & scheduled tasks)
├── scripts/                      # `setup.php`, `benchmark.php`, `http-benchmark.lua`
├── storage/                      # `app/`, `cache/`, `framework/cache/`, `logs/`
├── tests/                        # Unit, Integration, Feature, Architecture, Runtime, Fixtures
└── user_guide/                   # This developer handbook (EN + ID)
```

---

## 2. 13-Stage Deterministic Lifecycle

Every entry point (`public/index.php`, `public/worker.php`, `artisan`) boots `Application::boot(RuntimeMode $mode)` through 13 ordered stages (`Http`, `Console`, `QueueWorker`, or `Scheduler`):

1. `EnvironmentInitialization` — loads `.env` via `EnvLoader` (OS/platform env vars are preserved).
2. `ConfigurationLoading` — loads compiled `config.php` cache or `config/*.php`, sets timezone, validates `config/runtime.php`.
3. `ContainerInitialization` — binds core singletons (`Application`, `ContainerAdapter`, `ConfigInterface`, `ResettableRegistry`, `ModuleManager`, `ExtensionManager`).
4. `CoreServiceRegistration` — registers `RequestContext`, `EventDispatcher` (with `prependWildcard()` support), `ValidatorFactory`, `Router`, `ResponseEmitter`, `LoggerInterface`, `ExceptionRenderer`, `HttpKernel`.
5. `FeatureConfigurationLoading` — evaluates `config/features.php`.
6. `ModuleDiscovery` — loads compiled `modules.php` cache or manifests from `bootstrap/modules.php` (plus optional auto-discovery / Composer `extra.larapix.modules`).
7. `ExtensionDiscovery` — collects registered extension descriptors.
8. `DependencyValidation` — verifies topological module order, missing/disabled dependencies, cycles, extension runtime compatibility, and required PHP extensions/symbols.
9. `ProviderRegistration` — registers `Logging`, `Database`, `Cache`, and `Security` providers.
10. `ModuleRegistration` — loads config & registers `ServiceProvider` classes of enabled modules in dependency order.
11. `ExtensionRegistration` — binds disabled-extension guards and registers active extensions for the current `RuntimeMode`.
12. `RuntimeInitialization` — in `Http` mode, loads compiled `routes.php` cache or module `routes.php` files + `routes/api.php`.
13. `ApplicationReady` — boots all providers, module providers, and active extensions.

---

## 3. Unified JSON API Response Contract

Always return responses through `Larapix\Core\Http\ApiResponse`:

- `ApiResponse::success($data, 'Message', 200, $meta, $requestId)`
- `ApiResponse::created($data, 'Created', $requestId)` → HTTP `201`
- `ApiResponse::paginated($items, $total, $page, 'Message', $requestId)` → includes `meta.pagination`
- `ApiResponse::noContent($requestId)` → HTTP `204` with strictly empty body (RFC 9110)
- `ApiResponse::error('Message', 422, $errors, $requestId)` / `notFound()` / `unauthorized()` / `forbidden()`

Every HTTP response carries an `X-Request-Id` header (validated incoming UUID or freshly generated UUIDv7).

---

## 4. Persistent Worker Safety Rules

When running under **FrankenPHP Worker** (`public/worker.php`), the application boots **once** per worker process and handles up to `FRANKENPHP_MAX_REQUESTS` requests before recycling cleanly:

- **Never store per-request state in `static` properties** or un-reset singletons.
- Use **`RequestContext`** for request-scoped identity, request ID, IP address, and user agent.
- Any custom stateful singleton must implement `Larapix\Core\Contracts\ResettableInterface` and register in `ResettableRegistry`.
- `HttpKernel::terminate()` runs in `finally` after every request: calls `ResettableRegistry::resetAll()` (rolling back any leaked DB transactions and clearing `afterCommit` callbacks), flushes `Router` controller references, and calls `ContainerInterface::forgetScopedInstances()`. If cleanup fails, the worker retires immediately (`exit 1`) so FrankenPHP spawns a clean replacement.

---

## 5. Architecture Boundaries (Enforced by Pest Arch)

Run `php artisan test --testsuite=Architecture` to verify all 9 automated rules in `tests/Architecture/CoreBoundariesTest.php`:

1. Every PHP file in `core/`, `extensions/`, and `app/` declares `declare(strict_types=1);`.
2. `Larapix\Core\Contracts` contains interfaces only.
3. `Larapix\Core` never imports `App\*`, `Larapix\Extensions\*`, `Illuminate\Foundation`, or `Illuminate\Support\Facades`.
4. `App\*` never imports `Illuminate\Foundation` or `Illuminate\Support\Facades`.
5. `App\Modules\*\Http` never imports Eloquent `Model`, Eloquent `Builder`, or Query `Builder` directly.
6. `App\Modules\Auth` never couples directly to `App\Modules\User\UserModel` or `EloquentUserRepository`.
7. `Larapix\Extensions` never imports `App\Modules` or `Laravel Foundation`.
8. `App\Modules` never imports concrete extension drivers (`LocalStorageDriver`, `PhpRedisClient`, etc.) — inject interfaces (`StorageInterface`, `RedisClientInterface`, `QueueDispatcherInterface`) instead.
9. `Larapix\Core\Runtime` stays isolated from modules and extensions.
