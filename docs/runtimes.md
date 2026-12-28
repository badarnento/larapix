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

Global and route middleware follow container lifetimes. A class or transient binding is resolved per traversal, a scoped binding is shared within the request, and an explicitly bound singleton survives worker requests. Use scoped or transient bindings for mutable middleware and constructor-injected request data. Keep singletons stateless or explicitly reset their state. Changing the global middleware list invalidates the compiled closure chain.

## 3. Measuring performance

`php scripts/benchmark.php` reports the first application boot plus health dispatch after Composer autoload, repeated fresh Application instances in that CLI process, and 1,000 sequential dispatches through a warmed kernel. It reports which cache files are present. For a compiled comparison, run optimize in a disposable checkout, rerun the benchmark and clear its cache. These timings exclude network access and OS/PHP process startup.

For HTTP testing, choose one runtime at a time (`--profile frankenphp` for FrankenPHP Worker or `--profile fpm` for PHP-FPM + Nginx), use a disposable PostgreSQL database, enable `HEALTH_CHECK_DB=true`, migrate, and seed. Verify readiness reports database `ok`. Obtain a short-lived access token from the test login and supply it through `BENCH_BEARER` only for the authenticated sample.

```bash
wrk -t1 -c4 -d3s -s scripts/http-benchmark.lua "$BASE_URL/api/v1/health"
wrk -t1 -c4 -d3s -s scripts/http-benchmark.lua "$BASE_URL/api/v1/health/ready"
# With BENCH_BEARER exported for this invocation
wrk -t1 -c4 -d3s -s scripts/http-benchmark.lua "$BASE_URL/api/v1/auth/me"
```

The script counts non-200 responses and reports throughput, latency percentiles and socket errors separately. Record PHP container memory with Docker stats, restart counts and worker recycle settings. For a capacity decision, warm each endpoint, repeat longer runs at the expected concurrency and track memory over many recycle intervals.
