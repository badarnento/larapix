# AGENT.md — Larapix Engineering Guide

> **Status**: Verified API-first starter with shared HTTP runtime adapters, live-verified FrankenPHP Worker routing (`3/3/2` boot-ID reuse & recycle), hardened production PHP INI (`display_errors=Off`, `log_errors=On`), 0 Composer advisories, and 0 PHPStan Level 8 errors. See [docs/runtimes.md](docs/runtimes.md).
> Keep this file synchronized whenever architecture, tooling, or conventions change.

---

## 1. Project Identity

- **Name**: Larapix — *Laravel-inspired. API-optimized.*
- **Philosophy**: *"Keep what matters. Remove what doesn't. Build only what you need."*
- **What Larapix Is**: An independent, lightweight, modular, API-first PHP backend application starter composed from selected Laravel Illuminate Components.
- **What Larapix Is Not**: An official Laravel/Lumen product, a Laravel fork, a `laravel/framework` boilerplate, or a frontend framework (no Blade, Vite, React, Vue, or UI assets).

---

## 2. Non-Negotiable Architecture Rules

1. **No `laravel/framework` / No `Illuminate\Foundation\Application`**: Compose individual `illuminate/*` packages aligned to a single verified major version (`^13.49`).
2. **Zero Static Facades & Zero Global Request State**:
   - Route files return closures receiving `Router`: `return static function (Router $router): void { ... };`.
   - Application-owned request data belongs in the request, RequestContext or scoped bindings. Illuminate model and Symfony proxy process state are documented in docs/architecture.md.
3. **FrankenPHP Worker Safety**:
   - Every stateful singleton implements `Larapix\Core\Contracts\ResettableInterface` and registers with `ResettableRegistry`.
   - Worker execution runs inside `try/finally` calling `HttpKernel::terminate()` (`ResettableRegistry::resetAll()`, `Router::resetRequestState()`, `ContainerInterface::forgetScopedInstances()`), retires with exit code `1` on cleanup failure, and recycles at `FRANKENPHP_MAX_REQUESTS`.
4. **Flat Modules & Clean Boundaries**:
   - `make:module` defaults to 3 files (`module.php`, `routes.php`, `Http/<Name>Controller.php`), with `--layered` opt-in for complex domains.
   - `Http/` layers never import Eloquent models or query builders directly.
   - `Auth` never imports `App\Modules\User\UserModel` or `App\Modules\User\EloquentUserRepository` (depends on `UserCredentialsProviderInterface`).
   - Enforced automatically by [CoreBoundariesTest.php](tests/Architecture/CoreBoundariesTest.php).
5. **Core Independence**: `Larapix\Core` must never import `App\*` or `Larapix\Extensions\*`.
6. **4 Optional Backend Extensions — All OFF by Default**:
   - `scheduler`, `filesystem`, `queue`, `redis` under `extensions/` (flat single-level folders), controlled exclusively by `config/features.php`.
   - Disabled extensions never boot and throw `ExtensionNotEnabledException` on resolve. Optional external packages live in `composer.json` `suggest`.
7. **Unified HTTP Response Contract**:
   - Controllers, middleware, and `ExceptionRenderer` return `Larapix\Core\Http\ApiResponse` (`success`, `created`, `paginated`, `noContent`, `error`, `raw`) + `X-Request-Id`.
   - HTTP `204` responses MUST have an empty body (RFC 9110).
8. **No Fake Completion**: Never claim a runtime, migration, or integration is verified without executing real tests or probes.

---

## 3. Target Stack & Conventions

- **PHP**: `^8.4` in `composer.json` (local baseline `8.4+`/`8.5+`), PHP `8.5.14` Alpine FrankenPHP & PHP `8.4` FPM in Docker images.
- **Strict Typing**: `declare(strict_types=1);` in every PHP file; explicit parameter and return types; constructor property promotion; PER-CS2.0 via Laravel Pint.
- **Namespaces**:
  - `Larapix\Core\` → `core/` (`Application`, `Console`, `Contracts`, `Database`, `Extension`, `Http`, `Module`, `Runtime`, `Services`)
  - `Larapix\Extensions\` → `extensions/` (4 flat backend extensions: `Filesystem`, `Queue`, `Redis`, `Scheduler`)
  - `App\` → `app/` (`App\Modules\{Health,Auth,User,AuditTrails}` enabled by default; optional `Codebook` & `SystemSettings` disabled by default)
  - `Database\Seeders\` → `database/seeders/`
  - `Tests\` → `tests/` (6 flat suites: `Unit`, `Integration`, `Feature`, `Architecture`, `Runtime`, `Fixtures`)
- **CLI**: `symfony/console` via root `artisan` (`php artisan`, 25 default commands + 4 optional commands when `codebook`/`system_settings` are enabled).
- **Database**: Lazy `illuminate/database` (Eloquent + Query Builder + native `Migrator` with module-owned migrations & `DatabaseTransactionsManager` `afterCommit()`) with driver-aware `SchemaResolver` (`system`, `credentials`, `master` schemas on `pgsql`/`sqlsrv`, transparent unqualified fallback on `sqlite`/`mysql`); PostgreSQL default in `.env.example` and Compose, SQLite opt-in locally and `:memory:` in `phpunit.xml`.
- **Auth, Refresh Sessions & RBAC Starter**: `Auth` module with session-bound short-lived JWT (`lcobucci/jwt`, mandatory `exp`/`iat`/`iss`, optional `aud`, `AUTH_STATEFUL_ACCESS_TOKEN=true` enforced outside `local`/`testing`), DB-backed `credentials.refresh_sessions` + `credentials.refresh_token_history` (1 row/session, UUIDv7 `session_id`, in-place CAS rotation, strict `0s` replay revocation enforced outside `local`/`testing`, `AUTH_REFRESH_MAX_LIFETIME` ≥ 60s validated at bootstrap, atomic `AUTH_MAX_SESSIONS=2` eviction), configurable HttpOnly cookie transport (`AUTH_REFRESH_TRANSPORT=cookie|body|both`, default `cookie`) with Origin guards on cookie issuance (`/login`, `/verify-otp`) and consumption (`/refresh`, `/logout`), expired-Bearer + cookie `POST /logout`, opt-in `user_id`-bound 6-digit DB OTP (`credentials.auth_otps`) & Cloudflare Turnstile (both OFF by default), and RBAC (`role:` / `permission:` middleware + `credentials.{roles,permissions,role_permissions,user_roles}` with serialized last-admin locking).
- **QA Tools**: Pest (+ Pest Arch), PHPStan Level 8, Laravel Pint, GitHub Actions CI (`.github/workflows/ci.yml`).

---

## 4. Documentation

- **Framework Knowledge Base (`docs/`, excluded from `composer create-project` dist archives)**:
  - [docs/getting-started.md](docs/getting-started.md)
  - [docs/architecture.md](docs/architecture.md)
  - [docs/modules.md](docs/modules.md)
  - [docs/extensions.md](docs/extensions.md)
  - [docs/runtimes.md](docs/runtimes.md)
  - [docs/deployment.md](docs/deployment.md)
  - [docs/security.md](docs/security.md)
  - [docs/audit-trails.md](docs/audit-trails.md)
  - [docs/codebook-and-settings.md](docs/codebook-and-settings.md)
  - [docs/development.md](docs/development.md)
- **Bundled Developer User Guide (`user_guide/`, English + Bahasa Indonesia, included in `composer create-project`)**:
  - [user_guide/README.md](user_guide/README.md)
