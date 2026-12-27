# HTTP Runtimes & Performance Baseline

All 3 supported HTTP execution runtimes share the **exact same** `Larapix\Core\Http\HttpKernel`, `Router`, middleware stack, validation, exception rendering, and application modules.

---

## 1. Runtime Architecture

```text
core/Runtime/
├── HttpRuntimeInterface.php       # Shared runtime contract
├── SingleRequestRuntime.php       # Built-in Server and PHP-FPM + Nginx
├── FrankenPhpWorkerRuntime.php    # Persistent worker loop with try/finally cleanup & recycling
├── RuntimeManager.php             # Validates config/runtime.php & resolves adapter
└── router.php                     # PHP Built-in development server router script
```

| Runtime | Entry Point | Persistence | Best Use Case | Start Command |
| --- | --- | --- | --- | --- |
| **PHP Built-in Server** | `public/index.php` + `core/Runtime/router.php` | Per-request | Local development only | `php artisan serve --host=127.0.0.1 --port=8400` (`:8400`) |
| **FrankenPHP (Worker)** | `public/worker.php` | Persistent (`max_requests`) | High-throughput persistent API handling (`FRANKENPHP_WORKERS=1..N`) | `docker compose --profile frankenphp up --build` (`:8410`) |
| **PHP-FPM + Nginx** | `public/index.php` (via FastCGI) | Per-request | Traditional share-nothing FastCGI production stacks | `docker compose --profile fpm up --build` (`:8420`) |

> **Verified Live Worker Behavior**: `docker/frankenphp/Caddyfile` runs persistent worker mode directly (`php_server { index worker.php; try_files {path} worker.php }`). Verified live inside `dunglas/frankenphp:1-php8.4-bookworm` with `FRANKENPHP_WORKERS=1` and `FRANKENPHP_MAX_REQUESTS=3`: 8 sequential API requests all served from `/app/public/worker.php` with exact **`3 / 3 / 2`** boot-ID reuse and clean worker recycling, while preserving static files (`200`), query strings, and `/.env` (`404`).

Configure runtime defaults in [config/runtime.php](../config/runtime.php) (via `.env`):

```dotenv
HTTP_RUNTIME=builtin          # builtin | frankenphp | fpm
HTTP_HOST=127.0.0.1
HTTP_PORT=8400                # php artisan serve
FRANKENPHP_PORT=8410          # docker compose --profile frankenphp
FPM_NGINX_PORT=8420           # docker compose --profile fpm
FRANKENPHP_WORKERS=4          # set 1 for single persistent worker
FRANKENPHP_MAX_REQUESTS=1000
```

Invalid values fail fast during Lifecycle Stage 2 via `RuntimeConfigValidator`.

---

## 2. FrankenPHP Worker Mode Safety Contract

Because FrankenPHP Worker boots `Application` **once per worker process** and reuses memory across requests, Larapix enforces strict per-request isolation:

1. **Try/Finally Termination**: Every request in `FrankenPhpWorkerRuntime::run()` calls `HttpKernel::terminate()` inside `finally`.
2. **All Resets Attempted**: `ResettableRegistry::resetAll()` runs `reset()` on every registered stateful singleton (`RequestContext`, `JwtAuthGuard`, `DatabaseManager` uncommitted transaction rollback) — continuing through remaining services even if one throws, then throwing `ResetFailureException`.
3. **Unconditional Container & Router Cleanup**: `HttpKernel::terminate()` flushes `Router`'s cached controller/request references, `ContainerInterface::forgetScopedInstances()`, and bound `Request` instances in `finally`.
4. **Fail-Safe Worker Retirement**: If cleanup throws, `FrankenPhpWorkerRuntime::run()` breaks immediately and returns exit code `1`, propagated by `public/worker.php` (`exit($exitCode)`) so FrankenPHP replaces the worker before another request is served.
5. **Graceful Recycling & Periodic GC**: Workers recycle cleanly after `FRANKENPHP_MAX_REQUESTS` (default `1000`) and run `gc_collect_cycles()` every 100 requests to keep memory flat without per-request GC pauses.
6. **Pre-Compiled Global Middleware Pipeline**: `HttpKernel` builds its global middleware closure chain once per worker lifecycle rather than re-instantiating `Pipeline` on every request.

---

## 3. Performance Baseline

### In-Process Benchmark (`php scripts/benchmark.php`)
Measured on PHP `8.3.37` CLI (Linux, OPcache CLI disabled, no JIT):

| Execution Mode | Iterations | Throughput | Mean Latency | p50 | p95 | p99 | Memory Footprint |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| **Cold Bootstrap (Uncached)** | 50 | — | `4.285 ms` | `3.390 ms` | `4.561 ms` | `6.091 ms` | — |
| **Cold Bootstrap (`php artisan optimize`: config + modules + routes)** | 50 | — | `2.459 ms` | `1.730 ms` | `2.048 ms` | `2.192 ms` | — |
| **Warm Persistent Worker Loop** (`FrankenPhpWorkerRuntime`, 1,000 reqs) | 1,000 | **`7,092.2 req/s`** | `0.139 ms` | `0.130 ms` | `0.188 ms` | `0.322 ms` | `9.42 MB` → `9.46 MB` (`+38.1 KB`; `16 MB` peak) |

Reproduce locally:

```bash
php scripts/benchmark.php

# Compare with compiled config, module, and route caches:
php artisan optimize && php scripts/benchmark.php && php artisan cache:clear
```

### Live Container Verification
Measured on Docker `29.10.1` with PHP `8.4` containers built from [docker/Dockerfile](../docker/Dockerfile):

| Target / Check | Measured Result |
| --- | --- |
| Production PHP INI (`frankenphp` & `php-fpm`) | Both verified: `display_errors=Off`, `display_startup_errors=Off`, `log_errors=On`, `error_log=/dev/stderr`, `expose_php=Off` |
| Full Pest suite in PHP 8.4 container (`pdo_sqlite` active) | **89/90 passed (715 assertions, 0 DB skips)** in `1.50 s` — verifies all 5 migrations (`users`, `roles`, `permissions`, `role_permissions`, `user_roles`, `refresh_sessions`, `auth_otps`), rollback, transactions, and queries (only optional `ext-redis` skipped in slim image; passes on hosts with `phpredis`) |
| Live FrankenPHP Worker boot-ID reuse & recycle (`WORKERS=1`, `MAX_REQUESTS=3`) | 8/8 dynamic requests hit `/app/public/worker.php` with **`3 / 3 / 2`** boot-ID reuse, query strings preserved, static files `200`, `/.env` `404` |
| Live PostgreSQL 17 schema isolation smoke | `system.migrations`, `credentials.*`, and `master` schema isolation & safe rollback verified with zero warnings |
