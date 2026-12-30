# Architecture & Technology Stack

Larapix is an independent, lightweight, API-first backend application starter built by composing selected **Laravel Illuminate Components** (`illuminate/*`) behind a small, deterministic Larapix kernel.

> *"Keep what matters. Remove what doesn't. Build only what you need."*

---

## 1. Technology Stack

| Layer | Packages / Tools | Purpose |
| --- | --- | --- |
| **Runtime** | PHP `^8.4` (`8.4+`/`8.5+` local) / PHP `8.5.14` Alpine & `8.4` (Docker) | Strict typing, readonly classes, OPcache + JIT + preload |
| **DI & Events** | `illuminate/container`, `illuminate/events`, `illuminate/contracts` | Dependency injection, scoped bindings, application events |
| **HTTP & Routing** | `illuminate/http`, `illuminate/routing`, `illuminate/pipeline`, `illuminate/validation`, `illuminate/translation` | Request/response, compiled route matching, middleware, `FormRequest` validation |
| **Database** | `illuminate/database`, `illuminate/filesystem` | Lazy Eloquent ORM, Query Builder, native `Migrator` (with module migrations & `afterCommit`), driver-aware `pgsql`/`sqlsrv` schemas (`sqlite`/`mysql` fallback) |
| **Caching & Security** | `illuminate/cache`, `illuminate/hashing`, `illuminate/encryption`, `lcobucci/jwt` | File/Array cache, cache-backed rate limiting, Bcrypt, AES-256-CBC, session-bound JWT & refresh sessions |
| **Logging & Config** | `monolog/monolog`, `illuminate/config`, `vlucas/phpdotenv` | Structured daily/stderr logging, sensitive key redaction, `.env` loading |
| **CLI** | `symfony/console` | Root `artisan` (`php artisan`, 25 default commands + 4 optional module commands) |
| **Quality Assurance** | `pestphp/pest` (+ Pest Arch), `phpstan/phpstan` (Level 8), `laravel/pint` | Unit, Integration, Feature, Architecture, and Runtime tests + static analysis + PER/PSR-12 |
| **Deployment** | Multi-target `docker/Dockerfile` (`dunglas/frankenphp`, `php:8.4-fpm`, `nginx:1.28-alpine`) | FrankenPHP Worker and FastCGI production images |

Optional extension packages live in `composer.json` `suggest` (`ext-redis` for the Redis extension) and are never required by default.

---

## 2. System Layers

```mermaid
flowchart TB
    EP["Entry Points: public/index.php | public/worker.php | artisan"]
    RT["HTTP Runtimes: SingleRequestRuntime (Built-in / FPM) | FrankenPhpWorkerRuntime (FrankenPHP)"]
    CORE["Core Platform (Larapix\\Core): Application | Http & Router | Database | Services | Modules | Extensions"]
    MODS["Application Modules (App\\Modules): Health | Auth | User | AuditTrails (+ optional Codebook, SystemSettings)"]
    EXTS["Optional Backend Extensions (Larapix\\Extensions — 4 flat folders, OFF by default)"]

    EP --> RT --> CORE
    CORE --> MODS
    CORE -. "Enabled in config/features.php" .-> EXTS
```

---

## 3. Directory Structure

The entire codebase is kept deliberately flat (**32 subdirectories** across code and tests):

```text
larapix/
├── app/
│   └── Modules/
│       ├── Health/               # Minimal 3-file liveness & readiness module (+ Http/)
│       ├── Auth/                 # JWT, RefreshTokens/, Rbac/, Otp/, Http/, change-password
│       ├── User/                 # Paginated CRUD, Eloquent persistence, repository seam (+ Http/)
│       ├── AuditTrails/          # Opt-in transactional outbox audit logging (+ Commands/, Http/)
│       ├── Codebook/             # Optional reference data & cached lookups (disabled by default)
│       └── SystemSettings/       # Optional typed/encrypted dynamic settings (disabled by default)
├── artisan                       # CLI entry point (`php artisan`)
├── bootstrap/
│   ├── app.php                   # Application composition root
│   ├── runtime.php               # HTTP runtime factory
│   ├── providers.php             # Core service providers (Logging, Database, Cache, Security)
│   ├── modules.php               # Explicit production module manifest list
│   └── extensions.php            # Registered optional backend extensions
├── config/                       # app, auth, cache, database, features, http, logging, modules, runtime
├── core/                         # Unified platform root (Larapix\Core\*)
│   ├── Application/              # Application, Lifecycle, Container, Config, Env, Events, Uuid
│   ├── Console/                  # ConsoleKernel + Commands/ (19 built-in + 2 Auth commands in routes/console.php)
│   ├── Contracts/                # Stable platform interfaces
│   ├── Database/                 # Lazy DatabaseManager, SchemaResolver, UsesSchema, Migration, Runners
│   ├── Extension/                # ExtensionManager, AbstractExtension, ExtensionContext, exceptions
│   ├── Http/                     # HttpKernel, Router, ApiResponse, PageParams, FormRequest, Middleware/
│   ├── Module/                   # ModuleManager, ModuleDiscovery, ModuleDependencyResolver, Manifest
│   ├── Runtime/                  # SingleRequestRuntime, FrankenPhpWorkerRuntime, RuntimeManager, router.php
│   └── Services/                 # CacheManager, CacheRateLimiterStore, LoggerFactory, Security adapters
├── database/
│   ├── migrations/               # Driver-aware per-schema migrations
│   └── seeders/                  # Idempotent RBAC roles & permissions seeder (no hardcoded admin credentials)
├── docker/                       # Unified multi-target Dockerfile + frankenphp/, nginx/, php-fpm/ (+ preload.php)
├── docs/                         # Framework engineering knowledge base (excluded from create-project dist)
├── extensions/                   # 4 flat OFF-by-default backend extensions (no nested Contracts/)
│   ├── Filesystem/
│   ├── Queue/
│   ├── Redis/
│   └── Scheduler/
├── public/                       # Web document root ONLY (index.php, worker.php)
├── routes/                       # api.php, console.php
├── scripts/                      # setup.php, benchmark.php, http-benchmark.lua
├── storage/                      # cache/, framework/, logs/
├── tests/                        # 6 flat suites: Architecture/, Feature/, Fixtures/, Integration/, Runtime/, Unit/
└── user_guide/                   # Bilingual (EN + ID) developer handbook bundled in composer create-project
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
`php artisan optimize` always reads **fresh, uncached** `config/*.php`, module manifests, and routes (bypassing any stale pre-existing cache), validates all inputs, and publishes cache files atomically into `$app->cachePath()` (default `storage/framework/cache/`, overridable per release via `LARAPIX_CACHE_PATH`):
- `config.php` — merged configuration array.
- `modules.php` — pre-resolved module manifest list.
- `routes.php` — Symfony `CompiledUrlMatcher` array via Illuminate `RouteCollection::compile()` (automatically skipped and any stale `routes.php` removed if a route uses a closure handler/middleware).

Run `php artisan cache:clear` to remove all compiled caches and file-cache artifacts.

---

## 6. Dependency Boundaries (Enforced by Pest Arch)

[tests/Architecture/CoreBoundariesTest.php](../tests/Architecture/CoreBoundariesTest.php) automatically enforces:

1. **Strict Types Everywhere**: Every file in `Larapix\Core`, `Larapix\Extensions`, and `App` declares `strict_types=1`.
2. **Core Independence**: `Larapix\Core` (`core/Services` holds platform cache, logging, and security implementations; business logic stays strictly in `app/Modules`) never imports `App\*`, `Larapix\Extensions\*`, `Illuminate\Foundation\*`, or `Illuminate\Support\Facades\*`.
3. **Pure Contracts**: `Larapix\Core\Contracts` contains only interfaces.
4. **Zero Facades / Zero Laravel Foundation**: Neither `App` nor `Larapix\Extensions` may import `Illuminate\Foundation\*` or `Illuminate\Support\Facades\*`.
5. **Thin HTTP Layer**: `App\Modules\*\Http` never imports Eloquent `Model`, `Eloquent\Builder`, or `Query\Builder` directly.
6. **Cross-Module Isolation**: `App\Modules\Auth` never imports `App\Modules\User\UserModel` or `App\Modules\User\EloquentUserRepository` — it depends strictly on `UserCredentialsProviderInterface`.
7. **Extension Driver Isolation**: `App\Modules` never imports concrete extension drivers (`LocalStorageDriver`, `InMemoryQueueDriver`, `SyncQueueDriver`, `PhpRedisClient`).
8. **Runtime Isolation**: `Larapix\Core\Runtime` never imports `App\Modules\*` or `Larapix\Extensions\*`.


---

## 7. State Lifetime

The application, configuration, route definitions and singleton bindings live for the worker boot. RequestContext is a shared object whose identity, request ID and attributes are reinitialized and reset for every request. Scoped instances, matched route parameters, the controller and request bindings are released at termination. DB connections are reused and Larapix rolls back transactions opened through Illuminate on each resolved connection.

Eloquent maintains the resolver installed by Capsule and model boot caches in static properties. Symfony's trusted proxy list is process state initialized once during HTTP bootstrap (`TrustedProxiesMiddleware::configureFromConfig()`, rejecting `*` and `REMOTE_ADDR` outside `local`/`testing`) and is never reset per request. PHP timezone and environment configuration also apply across requests. Run one application configuration per worker and recycle on deployment. Custom code must avoid storing user or tenant data in static properties, config, connection session settings or long-lived singletons.

Dotenv reads process-only environment values when checking precedence and writes file values only to the PHP environment arrays. Firebase JWT operations temporarily change library clock/leeway settings and restore them in `finally`. These contracts assume sequential requests within a worker.
