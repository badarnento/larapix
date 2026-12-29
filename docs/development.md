# Development, CLI, Testing & CI

---

## 1. CLI Commands (`php artisan`)

Larapix provides **25 default Symfony Console commands** (plus **4 optional module commands** registered automatically when `codebook` or `system_settings` are enabled in [routes/console.php](../routes/console.php)):

| Command | Purpose |
| --- | --- |
| `php artisan serve [--host=] [--port=]` | Start the PHP built-in development server with `core/Runtime/router.php` |
| `php artisan key:generate [--force]` | Generate a 32-byte `base64:` `APP_KEY` into `.env` |
| `php artisan jwt:secret [--force]` | Generate a 64-hex-char (256-bit) `JWT_SECRET` into `.env` |
| `php artisan route:list` | List all registered HTTP methods, URIs, names, middleware, and actions |
| `php artisan module:list` | List discovered modules, versions, status, and declared dependencies |
| `php artisan extension:list` | List the 4 optional backend extensions, config status, active state, and runtimes |
| `php artisan make:module <Name> [--register] [--layered] [--force]` | Scaffold a 3-file module (or 6-file `--layered` hexagonal tree) |
| `php artisan make:controller <Name> [--module=] [--force]` | Generate a layout-aware API controller |
| `php artisan make:request <Name> [--module=] [--force]` | Generate a `FormRequest` validation class |
| `php artisan make:service <Name> [--module=] [--force]` | Generate a service class |
| `php artisan make:repository <Name> [--module=] [--force]` | Generate a repository interface + Eloquent implementation |
| `php artisan make:migration <name> [--table=] [--schema=master]` | Create a timestamped driver-aware `Larapix\Core\Database\Migration` file (defaults to `SchemaResolver::MASTER`) |
| `php artisan migrate` | Run pending migrations (creates `system` schema on PostgreSQL automatically) |
| `php artisan migrate:rollback [--step=]` | Roll back the last migration batch (or `N` individual migrations with `--step`) without dropping shared schemas |
| `php artisan migrate:status` | Display migration status and batch numbers |
| `php artisan db:seed [--class=]` | Seed default RBAC roles & permissions (no hardcoded credentials) |
| `php artisan auth:create-admin --email= [--name=] [--password=]` | Explicitly provision an admin user (refuses to modify or elevate existing accounts) |
| `php artisan auth:prune-tokens [--days=30]` | Delete expired and revoked refresh tokens older than the retention window |
| `php artisan audit:work [--once] [--batch=<N>] [--connection=]` | Process pending transactional `audit_outbox` events asynchronously into append-only `audit_trails` |
| `php artisan audit:failed [--limit=50] [--connection=]` | Inspect failed audit outbox events awaiting review or retry |
| `php artisan audit:retry [--id= \| --all] [--connection=]` | Re-queue failed audit outbox events for retry |
| `php artisan audit:prune [--days=90] [--outbox-days=7] [--connection=]` | Prune expired `audit_trails` and completed `audit_outbox` rows |
| `php artisan optimize` | Compile `config.php`, `modules.php`, and `routes.php` caches |
| `php artisan cache:clear` | Clear compiled framework caches and file-cache entries |
| `php artisan test [--testsuite=]` | Run Pest test suites |

---

## 2. Coding Standards

- `declare(strict_types=1);` in every PHP file.
- Explicit parameter and return types; constructor property promotion; `final readonly` value objects.
- Formatting: PER-CS2.0 / PSR-12 enforced via **Laravel Pint** ([pint.json](../pint.json)).
- Static analysis: **PHPStan Level 8** ([phpstan.neon](../phpstan.neon)) with zero ignored errors.
- No static Laravel facades (`Illuminate\Support\Facades\*`), no `Illuminate\Foundation\*`, no per-request static state.

---

## 3. Testing & Quality Assurance

Run the full QA pipeline locally:

```bash
composer qa        # composer validate --strict + Pint + PHPStan Level 8 + Pest
```

Individual commands:

```bash
composer lint      # vendor/bin/pint --test
composer lint:fix  # vendor/bin/pint
composer analyse   # vendor/bin/phpstan analyse --memory-limit=512M
composer test      # vendor/bin/pest
```

### Test Suites (`tests/`)

| Suite | Directory | Scope |
| --- | --- | --- |
| **Unit** | `tests/Unit/` | Application lifecycle, container, config, `SchemaResolver`, `ApiResponse`/`PageParams`, `ExceptionRenderer`, module/extension managers, logging redaction |
| **Integration** | `tests/Integration/` | Router & `FormRequest`, CLI commands & generators, database migrations/query counts/worker rollback, 4 backend extensions, module lifecycle |
| **Feature** | `tests/Feature/` | HTTP kernel, health/readiness probes, User CRUD & pagination, JWT + Refresh rotation/reuse detection, RBAC, change-password, CORS, trusted proxies, rate limiting |
| **Architecture** | `tests/Architecture/` | Pest Arch rules enforcing strict types, core independence, thin HTTP layers, cross-module isolation, and extension driver boundaries |
| **Runtime** | `tests/Runtime/` | Multi-runtime equivalence across Built-in, FrankenPHP Worker, and PHP-FPM, plus worker recycling, scoped reset, and `public/worker.php` exit code propagation |

> **SQLite & Redis Note**: [phpunit.xml](../phpunit.xml) configures `DB_CONNECTION=sqlite` (`:memory:`) and `RATE_LIMIT_STORE=memory`. Hosts without `ext-pdo_sqlite` automatically skip the direct SQLite PDO database integration tests (3 integration tests) and SQLite-backed `AuditTrails` feature tests while running all other feature/unit/architecture/runtime tests via in-memory fixtures. The live Redis integration test runs when `ext-redis` is loaded and `LARAPIX_TEST_REDIS=1` is set against a running Redis server.

---

## 4. Continuous Integration (`.github/workflows/ci.yml`)

Every push and pull request runs 3 GitHub Actions jobs:
1. **`qa`**: PHP `8.4` & `8.5` matrix (`pdo_sqlite`, `pdo_pgsql`) executing `composer qa` and verifying the opt-in SQLite setup workflow (`composer setup`, `migrate`, `db:seed`).
2. **`postgres-migrations`** (`Integration (PostgreSQL & Redis)`): Live `postgres:17-alpine` + authenticated `redis:7-alpine` executing live Redis client/Lua rate-limiter integration tests, `migrate`, `migrate:status`, `db:seed`, `auth:create-admin`, `auth:prune-tokens --days=0`, and `migrate:rollback` (verifying external tables survive rollback).
3. **`docker-build`**: Validates base and production Compose security invariants (fail-closed `CORS_ALLOWED_ORIGINS`, required secrets, Redis empty-password startup refusal, network isolation), builds all 3 `docker/Dockerfile` targets (`frankenphp`, `php-fpm`, `nginx`), runs a FrankenPHP Worker + PostgreSQL readiness smoke test (`/app/public/worker.php`, `/index.php` `404`, zero restarts), and runs a fresh-volume PHP-FPM + Nginx Unix-socket + PostgreSQL cold-start smoke test (zero port `9000` listeners, `660` socket, `200 /api/v1/health/ready`, `404 /worker.php`, `404 /.env`).
