# Architecture & Technology Stack

Larapi is an independent, lightweight, API-first backend application starter built by composing selected **Laravel Illuminate Components** (`illuminate/*`) behind a small, deterministic Larapi kernel.

> *"Keep what matters. Remove what doesn't. Build only what you need."*

---

## 1. Technology Stack

| Layer | Packages / Tools | Purpose |
| --- | --- | --- |
| **Runtime** | PHP `^8.3` (local) / PHP `8.4` (Docker) | Strict typing, readonly classes, OPcache + JIT + preload |
| **DI & Events** | `illuminate/container`, `illuminate/events`, `illuminate/contracts` | Dependency injection, scoped bindings, application events |
| **HTTP & Routing** | `illuminate/http`, `illuminate/routing`, `illuminate/pipeline`, `illuminate/validation`, `illuminate/translation` | Request/response, compiled route matching, middleware, `FormRequest` validation |
| **Database** | `illuminate/database`, `illuminate/filesystem` | Lazy Eloquent ORM, Query Builder, native `Migrator`, driver-aware PostgreSQL schemas |
| **Caching & Security** | `illuminate/cache`, `illuminate/hashing`, `illuminate/encryption`, `firebase/php-jwt` | File/Array cache, cache-backed rate limiting, Bcrypt, AES-256-CBC, stateless JWT |
| **Logging & Config** | `monolog/monolog`, `illuminate/config`, `vlucas/phpdotenv` | Structured daily/stderr logging, sensitive key redaction, `.env` loading |
| **CLI** | `symfony/console` | Canonical `bin/larapi` with root `artisan` alias (20 commands) |
| **Quality Assurance** | `pestphp/pest` (+ Pest Arch), `phpstan/phpstan` (Level 8), `laravel/pint` | Unit, Integration, Feature, Architecture, and Runtime tests + static analysis + PER/PSR-12 |
| **Deployment** | Multi-target `docker/Dockerfile` (`dunglas/frankenphp`, `php:8.4-fpm`, `nginx:1.27-alpine`) | Classic, Worker, and FastCGI production images |

Optional extension packages live in `composer.json` `suggest` (`ext-redis` for the Redis extension) and are never required by default.

---

## 2. System Layers

```mermaid
flowchart TB
    EP["Entry Points: public/index.php | public/worker.php | bin/larapi (artisan)"]
    RT["HTTP Runtimes: SingleRequestRuntime (Built-in / Classic / FPM) | FrankenPhpWorkerRuntime"]
    CORE["Core Platform (Larapi\\Core): Application | Http & Router | Database | Services | Modules | Extensions"]
    MODS["Application Modules (App\\Modules): Health | Auth (JWT + Refresh + RBAC) | User"]
    EXTS["Optional Backend Extensions (Larapi\\Extensions — 4 flat folders, OFF by default)"]

    EP --> RT --> CORE
    CORE --> MODS
    CORE -. "Enabled in config/features.php" .-> EXTS
```

---

## 3. Directory Structure

The entire codebase is kept deliberately flat (**32 subdirectories** across code and tests):

```text
larapi/
├── app/
│   └── Modules/
│       ├── Health/               # Minimal 3-file liveness & readiness module (+ Http/)
│       ├── Auth/                 # JWT, RefreshTokens/, Rbac/, Http/, change-password
│       └── User/                 # Paginated CRUD, Eloquent persistence, repository seam (+ Http/)
├── bin/
│   └── larapi                    # Canonical CLI entry point (root `artisan` forwards here)
├── bootstrap/
│   ├── app.php                   # Application composition root
│   ├── runtime.php               # HTTP runtime factory
│   ├── providers.php             # Core service providers (Logging, Database, Cache, Security)
│   ├── modules.php               # Explicit production module manifest list
│   └── extensions.php            # Registered optional backend extensions
├── config/                       # app, auth, cache, database, features, http, logging, modules, runtime
├── core/                         # Unified platform root (Larapi\Core\*)
│   ├── Application/              # Application, Lifecycle, Container, Config, Env, Events, Uuid
│   ├── Console/                  # ConsoleKernel + Commands/ (19 built-in commands)
│   ├── Contracts/                # Stable platform interfaces
│   ├── Database/                 # Lazy DatabaseManager, SchemaResolver, UsesSchema, Migration, Runners
│   ├── Extension/                # ExtensionManager, AbstractExtension, ExtensionContext, exceptions
│   ├── Http/                     # HttpKernel, Router, ApiResponse, PageParams, FormRequest, Middleware/
│   ├── Module/                   # ModuleManager, ModuleDiscovery, ModuleDependencyResolver, Manifest
│   ├── Runtime/                  # SingleRequestRuntime, FrankenPhpWorkerRuntime, RuntimeManager, router.php
│   └── Services/                 # CacheManager, CacheRateLimiterStore, LoggerFactory, Security adapters
├── database/
│   ├── migrations/               # Driver-aware per-schema migrations
│   └── seeders/                  # Idempotent RBAC & admin seeder
├── docker/                       # Unified multi-target Dockerfile + frankenphp/, nginx/, php-fpm/ (+ preload.php)
├── docs/                         # Flat documentation guides (8 Markdown files, 0 subfolders)
├── extensions/                   # 4 flat OFF-by-default backend extensions (no nested Contracts/)
│   ├── Filesystem/
│   ├── Queue/
│   ├── Redis/
│   └── Scheduler/
├── public/                       # Web document root ONLY (index.php, worker.php)
├── routes/                       # api.php, console.php
├── scripts/                      # benchmark.php
├── storage/                      # cache/, framework/, logs/
└── tests/                        # 6 flat suites: Architecture/, Feature/, Fixtures/, Integration/, Runtime/, Unit/
```

---

## 4. 13-Stage Deterministic Lifecycle

`Application::boot(RuntimeMode $mode)` executes 13 observable, ordered stages directly with fail-fast `LifecycleException` diagnostics and a double-boot guard:

1. `EnvironmentInitialization` — loads `.env` via `EnvLoader` (skippable via `withoutEnvLoading()`).
2. `ConfigurationLoading` — loads `$app->cachePath('config.php')` if compiled, otherwise `config/*.php`, sets timezone, and validates `config/runtime.php`.
3. `ContainerInitialization` — binds core instances (`Application`, `ContainerAdapter`, `ConfigRepository`, `ResettableRegistry`, `ModuleManager`, `ExtensionManager`).
4. `CoreServiceRegistration` — registers `RequestContext`, `Illuminate\Contracts\Events\Dispatcher`, `ValidatorFactory`, default `RateLimiterStoreInterface`, `Router`, `ResponseEmitter`, `LoggerInterface`, `ExceptionRenderer`, and `HttpKernel`.
5. `FeatureConfigurationLoading` — reads `config/features.php` and builds the enabled feature map.
6. `ModuleDiscovery` — loads compiled `$app->moduleCachePath()`, explicit `bootstrap/modules.php`, and optional auto-discovery.
7. `ExtensionDiscovery` — constructs the listed extension descriptors and rejects duplicate names.
8. `DependencyValidation` — validates extension dependencies, runtime compatibility, optional Composer package presence, and module topological order (detecting duplicates, missing deps, disabled deps, and cycles).
9. `ProviderRegistration` — registers core service providers (`Logging`, `Database`, `Cache`, `Security`).
10. `ModuleRegistration` — registers enabled module configs and `ServiceProvider` classes in dependency order.
11. `ExtensionRegistration` — binds disabled-service guards and registers the enabled extensions compatible with the current `RuntimeMode`.
12. `RuntimeInitialization` — in `RuntimeMode::Http`, invokes `Application::loadRoutes()` to hydrate `Router` from `$app->cachePath('routes.php')` if compiled, or loads module `routes.php` files and `routes/api.php`.
13. `ApplicationReady` — boots providers, module providers, and active extensions.

Failures in any stage throw `LifecycleException` carrying the exact failing `LifecycleStage`. Inspect completed stages via `$app->completedStages()`.

---

## 5. HTTP Request Lifecycle & Compiled Caching

```mermaid
sequenceDiagram
    participant Client
    participant Runtime as HTTP Runtime Adapter
    participant Kernel as HttpKernel
    participant Router as Router (illuminate/routing)
    participant Action as Controller / FormRequest
    participant Reset as ResettableRegistry

    Client->>Runtime: HTTP Request
    Runtime->>Kernel: handle(Request)
    Kernel->>Kernel: Bind Request + init RequestContext
    Kernel->>Router: Pre-compiled global middleware -> dispatch()
    Router->>Action: Route middleware (auth, permission, throttle) -> Action
    Action-->>Kernel: ApiResponse / Response
    Kernel-->>Runtime: Response (+ X-Request-Id)
    Runtime->>Client: ResponseEmitter::emit() (strips X-Powered-By)
    Runtime->>Kernel: finally: terminate(Request, Response)
    Kernel->>Reset: resetAll() + router.resetRequestState() + forgetScopedInstances()
```

### Production Optimization (`php artisan optimize`)
`php artisan optimize` always reads **fresh, uncached** `config/*.php`, module manifests, and routes (bypassing any stale pre-existing cache), validates all inputs, and publishes cache files atomically into `$app->cachePath()` (default `storage/framework/cache/`, overridable per release via `LARAPI_CACHE_PATH`):
- `config.php` — merged configuration array.
- `modules.php` — pre-resolved module manifest list.
- `routes.php` — Symfony `CompiledUrlMatcher` array via Illuminate `RouteCollection::compile()` (automatically skipped and any stale `routes.php` removed if a route uses a closure handler/middleware).

Run `php artisan cache:clear` to remove all compiled caches and file-cache artifacts.

---

## 6. Dependency Boundaries (Enforced by Pest Arch)

[tests/Architecture/CoreBoundariesTest.php](../tests/Architecture/CoreBoundariesTest.php) automatically enforces:

1. **Strict Types Everywhere**: Every file in `Larapi\Core`, `Larapi\Extensions`, and `App` declares `strict_types=1`.
2. **Core Independence**: `Larapi\Core` (`core/Services` holds platform cache, logging, and security implementations; business logic stays strictly in `app/Modules`) never imports `App\*`, `Larapi\Extensions\*`, `Illuminate\Foundation\*`, or `Illuminate\Support\Facades\*`.
3. **Pure Contracts**: `Larapi\Core\Contracts` contains only interfaces.
4. **Zero Facades / Zero Laravel Foundation**: Neither `App` nor `Larapi\Extensions` may import `Illuminate\Foundation\*` or `Illuminate\Support\Facades\*`.
5. **Thin HTTP Layer**: `App\Modules\*\Http` never imports Eloquent `Model`, `Eloquent\Builder`, or `Query\Builder` directly.
6. **Cross-Module Isolation**: `App\Modules\Auth` never imports `App\Modules\User\UserModel` or `App\Modules\User\EloquentUserRepository` — it depends strictly on `UserCredentialsProviderInterface`.
7. **Extension Driver Isolation**: `App\Modules` never imports concrete extension drivers (`LocalStorageDriver`, `InMemoryQueueDriver`, `SyncQueueDriver`, `PhpRedisClient`).
8. **Runtime Isolation**: `Larapi\Core\Runtime` never imports `App\Modules\*` or `Larapi\Extensions\*`.
