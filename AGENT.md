# AGENT.md — Larapi Engineering Guide

> **Status**: Verified API-first starter with shared HTTP runtime adapters, live-verified FrankenPHP Worker routing (`3/3/2` boot-ID reuse & recycle), hardened production PHP INI (`display_errors=Off`, `log_errors=On`), 0 Composer advisories, and 0 PHPStan Level 8 errors. See [docs/runtimes.md](docs/runtimes.md).
> Keep this file synchronized whenever architecture, tooling, or conventions change.

---

## 1. Project Identity

- **Name**: Larapi — *Laravel-inspired. API-optimized.*
- **Philosophy**: *"Keep what matters. Remove what doesn't. Build only what you need."*
- **What Larapi Is**: An independent, lightweight, modular, API-first PHP backend application starter composed from selected Laravel Illuminate Components.
- **What Larapi Is Not**: An official Laravel/Lumen product, a Laravel fork, a `laravel/framework` boilerplate, or a frontend framework (no Blade, Vite, React, Vue, or UI assets).

---

## 2. Non-Negotiable Architecture Rules

1. **No `laravel/framework` / No `Illuminate\Foundation\Application`**: Compose individual `illuminate/*` packages aligned to a single verified major version (`^13.49`).
2. **Zero Static Facades & Zero Global Request State**:
   - Route files return closures receiving `Router`: `return static function (Router $router): void { ... };`.
   - Per-request state lives exclusively in `RequestContext` — never in static properties.
3. **FrankenPHP Worker Safety**:
   - Every stateful singleton implements `Larapi\Core\Contracts\ResettableInterface` and registers with `ResettableRegistry`.
   - Worker execution runs inside `try/finally` calling `HttpKernel::terminate()` (`ResettableRegistry::resetAll()`, `Router::resetRequestState()`, `ContainerInterface::forgetScopedInstances()`), retires with exit code `1` on cleanup failure, and recycles at `FRANKENPHP_MAX_REQUESTS`.
4. **Flat Modules & Clean Boundaries**:
   - `make:module` defaults to 3 files (`module.php`, `routes.php`, `Http/<Name>Controller.php`), with `--layered` opt-in for complex domains.
   - `Http/` layers never import Eloquent models or query builders directly.
   - `Auth` never imports `App\Modules\User\UserModel` or `App\Modules\User\EloquentUserRepository` (depends on `UserCredentialsProviderInterface`).
   - Enforced automatically by [CoreBoundariesTest.php](tests/Architecture/CoreBoundariesTest.php).
5. **Core Independence**: `Larapi\Core` must never import `App\*` or `Larapi\Extensions\*`.
6. **4 Optional Backend Extensions — All OFF by Default**:
   - `scheduler`, `filesystem`, `queue`, `redis` under `extensions/` (flat single-level folders), controlled exclusively by `config/features.php`.
   - Disabled extensions never boot and throw `ExtensionNotEnabledException` on resolve. Optional external packages live in `composer.json` `suggest`.
7. **Unified HTTP Response Contract**:
   - Controllers, middleware, and `ExceptionRenderer` return `Larapi\Core\Http\ApiResponse` (`success`, `created`, `paginated`, `noContent`, `error`, `raw`) + `X-Request-Id`.
   - HTTP `204` responses MUST have an empty body (RFC 9110).
8. **No Fake Completion**: Never claim a runtime, migration, or integration is verified without executing real tests or probes.

---

## 3. Target Stack & Conventions

- **PHP**: `^8.3` in `composer.json` (local baseline), PHP `8.4` in Docker images.
- **Strict Typing**: `declare(strict_types=1);` in every PHP file; explicit parameter and return types; constructor property promotion; PER-CS2.0 via Laravel Pint.
- **Namespaces**:
  - `Larapi\Core\` → `core/` (`Application`, `Console`, `Contracts`, `Database`, `Extension`, `Http`, `Module`, `Runtime`, `Services`)
  - `Larapi\Extensions\` → `extensions/` (4 flat backend extensions: `Filesystem`, `Queue`, `Redis`, `Scheduler`)
  - `App\` → `app/` (`App\Modules\{Health,Auth,User}`)
  - `Database\Seeders\` → `database/seeders/`
  - `Tests\` → `tests/` (6 flat suites: `Unit`, `Integration`, `Feature`, `Architecture`, `Runtime`, `Fixtures`)
- **CLI**: `symfony/console` via canonical `bin/larapi` with root `artisan` forwarding alias (20 commands).
- **Database**: Lazy `illuminate/database` (Eloquent + Query Builder + native `Migrator`) with driver-aware `SchemaResolver` (`system`, `credentials`, `master` schemas on `pgsql`/`sqlsrv`, transparent unqualified fallback on `sqlite`/`mysql`); PostgreSQL (`pgsql`) default in `config/database.php` and `.env.example`, SQLite `:memory:` in `phpunit.xml`.
- **Auth, Refresh Sessions & RBAC Starter**: `Auth` module with session-bound short-lived JWT (`firebase/php-jwt`, `AUTH_STATEFUL_ACCESS_TOKEN=true` for instant revocation), DB-backed `credentials.refresh_sessions` (1 row/session, UUIDv7 `session_id`, in-place CAS rotation, `AUTH_MAX_SESSIONS=2` eviction, zero-Redis 30s reuse grace window), configurable HttpOnly cookie transport (`AUTH_REFRESH_TRANSPORT=cookie|body|both`, default `cookie`), expired-Bearer + cookie `POST /logout`, opt-in 6-digit DB OTP (`credentials.auth_otps`) & Cloudflare Turnstile (both OFF by default), and RBAC (`role:` / `permission:` middleware + `credentials.{roles,permissions,role_permissions,user_roles}`).
- **QA Tools**: Pest (+ Pest Arch), PHPStan Level 8, Laravel Pint, GitHub Actions CI (`.github/workflows/ci.yml`).

---

## 4. Documentation

- [docs/getting-started.md](docs/getting-started.md)
- [docs/architecture.md](docs/architecture.md)
- [docs/modules.md](docs/modules.md)
- [docs/extensions.md](docs/extensions.md)
- [docs/runtimes.md](docs/runtimes.md)
- [docs/deployment.md](docs/deployment.md)
- [docs/security.md](docs/security.md)
- [docs/development.md](docs/development.md)
