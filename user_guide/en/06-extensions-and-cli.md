# 6. Optional Extensions, CLI Commands & QA

> [← Built-In & Optional Modules](05-built-in-and-optional-modules.md) · [Bahasa Indonesia](../id/06-extensions-and-cli.md) · [Next: Deployment & Runtimes →](07-deployment-and-runtimes.md)

---

## 1. Optional Backend Extensions (`extensions/`)

All 4 extensions are **disabled by default** in `config/features.php`. Disabled extensions never boot and throw `ExtensionNotEnabledException` if resolved.

| Extension | `.env` Flag | Supported Runtimes | Interface to Inject | Notes |
| --- | --- | --- | --- | --- |
| **`scheduler`** | `FEATURE_SCHEDULER=true` | `console`, `scheduler` only | `SchedulerInterface` | Built-in 5-field cron matcher; `withoutOverlapping` uses atomic `LockProvider` and fails closed without one. Invoke via `php artisan schedule:run` |
| **`filesystem`** | `FEATURE_FILESYSTEM=true` | All runtimes | `StorageInterface` | Built-in `local` driver with path-traversal protection (`FILESYSTEM_DRIVER=local`); unsupported drivers fail fast |
| **`queue`** | `FEATURE_QUEUE=true` | All runtimes | `QueueDispatcherInterface` | Built-in `sync`, `memory`, `database` (`system.queue_jobs`), and `redis` drivers (`QUEUE_DRIVER=...`); persistent jobs implement `SerializableJobInterface` (JSON-only) |
| **`redis`** | `FEATURE_REDIS=true` | All runtimes | `RedisClientInterface` | Requires PHP `ext-redis`; lazy TCP socket; enforces non-empty `REDIS_PASSWORD` outside `local`/`testing` |

Always inject the **interface** (`StorageInterface`, `RedisClientInterface`, `QueueDispatcherInterface`, `SchedulerInterface`), never the concrete driver class.

---

## 2. Artisan CLI Reference (`php artisan`)

Larapix ships **25 default commands** plus **4 optional module commands** (enabled automatically with `codebook` / `system_settings`):

| Command | Purpose |
| --- | --- |
| `php artisan serve [--host=] [--port=]` | Start local PHP built-in server (default `:8400`) |
| `php artisan key:generate [--force]` | Generate 32-byte `base64:` `APP_KEY` into `.env` |
| `php artisan jwt:secret [--force]` | Generate 64-hex `JWT_SECRET` into `.env` |
| `php artisan module:list` | List discovered modules, versions, status, and dependencies |
| `php artisan route:list` | List registered HTTP routes, middleware, and controller actions |
| `php artisan extension:list` | List optional extensions, config status, and runtime compatibility |
| `php artisan make:module <Name> [--register] [--layered] [--force]` | Generate a 3-file module (or 6-file `--layered` tree) |
| `php artisan make:controller <Name> [--module=] [--force]` | Generate an API controller |
| `php artisan make:request <Name> [--module=] [--force]` | Generate a `FormRequest` validator |
| `php artisan make:service <Name> [--module=] [--force]` | Generate a business service |
| `php artisan make:repository <Name> [--module=] [--force]` | Generate a repository interface + Eloquent implementation |
| `php artisan make:migration <name> [--table=] [--schema=master]` | Generate a driver-aware portable migration |
| `php artisan migrate` / `migrate:status` / `migrate:rollback [--step=]` | Manage core + enabled module migrations |
| `php artisan db:seed [--class=]` | Seed default RBAC roles & permissions |
| `php artisan auth:create-admin --email= [--name=] [--password=]` | Provision an operator admin (refuses to elevate existing users) |
| `php artisan auth:prune-tokens [--days=30]` | Prune expired/revoked refresh sessions and OTPs |
| `php artisan audit:work [--once] [--batch=] [--connection=]` | Process transactional `audit_outbox` asynchronously |
| `php artisan audit:failed` / `audit:retry` / `audit:prune` | Inspect, retry, and prune audit records |
| `php artisan codebook:cache-clear [--set=]` *(when `codebook` enabled)* | Invalidate shared Codebook caches |
| `php artisan settings:get` / `settings:set` / `settings:cache-clear` *(when `system_settings` enabled)* | Read, write, and clear SystemSettings |
| `php artisan queue:work` / `queue:failed` / `queue:retry` *(when `FEATURE_QUEUE=true`)* | Process queued jobs, inspect dead-letter failures, and retry failed jobs |
| `php artisan optimize` / `cache:clear` | Compile or clear `config.php`, `modules.php`, and `routes.php` caches |
| `php artisan test [--testsuite=]` | Run Pest test suites |

---

## 3. Quality Assurance Pipeline

```bash
composer qa        # composer validate --strict + Pint + PHPStan Level 8 + Pest
composer lint      # vendor/bin/pint --test (PER-CS2.0 / PSR-12)
composer lint:fix  # vendor/bin/pint
composer analyse   # vendor/bin/phpstan analyse --memory-limit=512M (Level 8)
composer test      # vendor/bin/pest (Unit, Integration, Feature, Architecture, Runtime)
```

> Hosts without `ext-pdo_sqlite` automatically skip SQLite-backed database/module tests while running all in-memory unit, feature, security, runtime, and architecture tests. Run inside Docker (`frankenphp` image) or with `ext-pdo_sqlite` installed to execute the full suite.
