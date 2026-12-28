# Larapix Final Security & Operational Hardening Report

Date: 2026-12-28

This report documents the security and architecture hardening pass across Waves 1–4, the 10 mandatory architectural guardrails enforced throughout implementation, observed verification results, and explicit boundaries/items not executed in this environment.

---

## 1. Confirmed Fixes Implemented

### Wave 1 — Access Control, Session/Privilege Invalidation & Fail-Closed Defaults
- **Closed public self-registration PII disclosure**: Moved `POST /api/v1/users` behind `auth` + `permission:users.write` ([app/Modules/User/routes.php](../../app/Modules/User/routes.php)) and removed `users.read` from default role `user` ([DatabaseRbacRepository.php](../../app/Modules/Auth/Rbac/DatabaseRbacRepository.php)). Standard users read their own profile via `GET /api/v1/auth/me`.
- **Cross-module session & OTP invalidation (Guardrails #2, #3, #8)**: Introduced application-level contract `UserSessionInvalidatorInterface` + `AuthSessionInvalidator` and `TransactionManagerInterface` (implemented by `DatabaseManager`) without coupling Core or Auth to User persistence internals. Sessions and pending OTPs are atomically revoked on:
  - `RbacService::syncUserRoles()` (eliminating demoted-admin self-re-escalation via stale JWTs),
  - `RbacService::syncRolePermissions()` (invalidating all users assigned to a modified role),
  - `UserService::update(isActive: false)` and `UserService::delete()` (eliminating zombie sessions upon reactivation),
  - `ChangePasswordService::change()` (purging pending `credentials.auth_otps` alongside all active sessions).
- **Anti-self-lockout & last-admin guards**: Added `AdminLockoutException` (`409 Conflict`) preventing self-deactivation, self-deletion, self-demotion, or stripping `roles.manage` from the last active administrator.
- **Throttled password changes**: Added `throttle:5,60` to `POST /api/v1/auth/change-password` ([app/Modules/Auth/routes.php](../../app/Modules/Auth/routes.php)).
- **Fail-closed environment allowlist & Guardrail #4**: Added `Env::normalizeEnvironment()` and `Env::isDevelopmentEnvironment()` permitting relaxed defaults **only** for `local` and `testing`. All other values (`staging`, `prod`, `production`, `development`, empty, unknown) fail closed:
  - `LogOtpDelivery` throws `ConfigurationException`,
  - `AUTH_REFRESH_COOKIE_SECURE` is forced `true`,
  - `config/http.php` defaults `CORS_ALLOWED_ORIGINS` to `''`,
  - `AuthServiceProvider::boot()` rejects `AUTH_STATEFUL_ACCESS_TOKEN=false` and `AUTH_REFRESH_MAX_LIFETIME <= 0`,
  - `FirebaseJwtTokenService::validateConfiguration()` enforces RFC 7518 minimum HMAC key lengths (`HS256` ≥ 32B, `HS384` ≥ 48B, `HS512` ≥ 64B) at bootstrap.
- **Secret file hygiene & log redaction**: `OptimizeCommand` and `EnvFileWriter` create same-filesystem temp files with `0600` permissions before atomic `rename()`, check every write/chmod/rename result, and guard cache export against non-exportable values. Expanded `config/logging.php` `redacted_keys` and added inline `Bearer` token redaction in `SensitiveDataRedactor`.

### Wave 2 — Auth Hardening, Token History & Atomic Rate Limiting
- **Refresh token history & absolute session lifetime (Guardrail #5)**: Added migration `2026_01_01_000005_add_session_hardening_and_token_history.php` (`generation`, `absolute_expires_at` on `credentials.refresh_sessions`, plus `credentials.refresh_token_history`). Rotation atomically updates the session via CAS without extending `absolute_expires_at` and archives the consumed token hash. Replay of any historical generation older than the immediately previous token (or past the 30s concurrency grace window) revokes the entire session. Concurrent refresh losers within the grace window receive `401` without ever creating a second valid token branch.
- **Atomic `AUTH_MAX_SESSIONS` enforcement**: Added `createWithSessionLimit()` serializing eviction + insert inside a transaction with per-user row locking on row-locking drivers.
- **Login & OTP hardening**:
  - `LoginService` computes a lazy dummy hash via configured `PasswordHasherInterface` (matching algorithm & cost) and returns identical `"Invalid email or password."` for nonexistent, invalid-password, and inactive accounts.
  - Enforced strict 72-byte maximum password length (`strlen() <= 72`) on `StoreUserRequest`, `LoginRequest`, and `ChangePasswordRequest` (preventing silent bcrypt truncation).
  - `OtpService` + `DatabaseOtpRepository`: atomic `issueIfAllowed()` (row-locked cooldown check + upsert), hash-guarded `deleteIfHashMatches()` and `incrementAttempts()`, Turnstile verification on `/verify-otp`, dummy hash verification when no challenge exists, and expired OTP pruning via `auth:prune-tokens`.
  - Truncated `user_agent` to ≤ 512 chars.
- **Rate limiter & FileStore hardening + optional Redis Lua limiter (Guardrails #6, #7)**:
  - `RateLimitMiddleware`: canonical route identity (`method + route name/template`), dual IP + normalized hashed account identifier (`throttle:10,60,email`), and fail-closed `503` when the rate-limit backend errors.
  - `CacheManager`: `serializableClasses: false` on `FileStore` and race-safe `mkdir(..., 0750, true)`.
  - `CacheRateLimiterStore`: single-node atomic `FileStore::lock()` synchronization with guaranteed `release()` in `finally` + bounded expired-file GC.
  - `CacheClearCommand`: recursively removes nested `FileStore` subdirectories while preserving `storage/cache/.gitkeep`.
  - `InMemoryRateLimiterStore`: development-only store with expired-entry pruning and hard cap that fails closed instead of evicting active security buckets.
  - `PhpRedisClient` & `RedisRateLimiterStore`: bounded `OPT_READ_TIMEOUT`, socket disconnect/reset on `RedisException` (never poisoning workers), safe retry policy (retrying **only** strictly idempotent reads `get`/`exists`/`ping`, never mutating/Lua calls), atomic Lua `INCR`/`EXPIRE`/`TTL` limiter, and fail-fast boot validation in `CacheServiceProvider::boot()` when `RATE_LIMIT_STORE=redis` without active Redis.

### Wave 3 — Worker Isolation, HTTP Pipeline, Storage, Pagination, Migration Locks & Scheduler
- **Bootstrap-once `TrustedProxiesMiddleware` (Guardrail #1)**: Configured once during `Application::initializeRuntime(RuntimeMode::Http)`, removed from per-request global middleware, never reset in `HttpKernel::terminate()`. Defaults strictly to `X-Forwarded-For | Proto | Port`, supports configurable `TRUSTED_PROXY_HEADERS`, and rejects `*` outside `local`/`testing`.
- **HTTP pipeline**: `FormRequest` reads strictly body input on non-GET/HEAD requests and rejects malformed JSON with `400 Bad Request`; `HttpKernel` runs `$response->prepare($request)` uniformly while restoring `default_mimetype`; `ExceptionRenderer` omits `errors` on `5xx` when `debug=false`; `HealthController` removes `environment`/`runtime` metadata and applies bounded timeout to `DatabaseManager::ping()`.
- **Worker & queue cleanup**: `DatabaseManager::reset()` flushes/disables query logs, resets query duration & modification flags, and rolls back both Illuminate transactions and raw PDO transactions; `QueueWorker` forgets scoped container instances in `finally` and runs periodic `gc_collect_cycles()`; `public/worker.php` logs `$runtime->lastCleanupError()` on abnormal exit.
- **Storage, pagination, migrations & scheduler**:
  - `LocalStorageDriver`: canonical root validation, symlink rejection on every path component, `realpath()` ancestor checks, race-safe `mkdir`, atomic temp-file + `rename()`.
  - `PageParams`: bounded positive integers with pre-multiplication overflow guard and configurable `PAGINATION_MAX_OFFSET` (default `100000`), returning `422` instead of HTTP `500`.
  - `MigrationRunner`: session-level PostgreSQL `pg_try_advisory_lock` (and MySQL `GET_LOCK`) with timeout and guaranteed unlock in `finally`.
  - `ScheduleRegistry`: per-task `try/catch` error isolation, `finally` reset of `ResettableRegistry` + scoped container instances, and optional `withoutOverlapping` lock support.

### Wave 4 — Container & Runtime Hardening
- **`docker/frankenphp/Caddyfile` & `core/Runtime/router.php`**: Blocked direct `*.php` execution, added configurable `request_body { max_size {$MAX_REQUEST_BODY_SIZE:4MB} }` and `servers.timeouts`, and removed `public/index.php` from the `frankenphp` image stage.
- **`docker/php-fpm/www.conf` & `production.ini`**: Added `request_terminate_timeout = 65s`, removed deprecated `E_STRICT` on PHP 8.4, set explicit `memory_limit`, `max_execution_time`, `post_max_size`, and `upload_max_filesize`.
- **`docker/Dockerfile` & `docker/nginx/default.conf`**: Compiled `ext-redis` in both FrankenPHP and PHP-FPM builder stages, set Nginx `client_max_body_size 4M`, removed duplicate security headers, and limited Nginx write ownership strictly to `/var/cache/nginx`.
- **`docker-compose.production.yml` & `.github/workflows/ci.yml`**: Isolated `nginx` ↔ `php-fpm` onto a dedicated internal `fpm` network (removing `php-fpm` from `default`) and verified the network boundary in CI assertions.

---

## 2. Verification Results Observed

| Verification | Command / Scope | Observed Result |
| --- | --- | --- |
| Composer validation | `composer validate --strict` | **Passed** |
| Code style | `vendor/bin/pint --test` | **Passed** (0 diffs) |
| Static analysis | `vendor/bin/phpstan analyse --memory-limit=512M` | **Passed** — Level 8, **212 files, 0 errors** |
| Automated tests | `vendor/bin/pest` (PHP 8.3.37 host) | **114 passed, 3 skipped (`ext-pdo_sqlite`), 937 assertions**, 0 warnings/deprecations |
| Architecture rules | `Tests\Architecture\CoreBoundariesTest` | **9/9 passed** (strict types, core independence, cross-module & extension boundaries) |
| Patch hygiene | `git diff --check` | **Passed** |
| Production Compose config | Negative missing-secret test + positive JSON assertions | **Passed** (`CORS_ALLOWED_ORIGINS=""`, `data` & `fpm` internal networks, `php-fpm` detached from `default`, no Postgres/Redis host ports) |

---

## 3. Unsupported Guarantees, Deferred Items & Tests Not Executed

- **Host SQLite PDO tests (NOT RUN locally)**: 3 direct SQLite PDO integration tests in `DatabaseAndMigrationTest` were skipped because host PHP 8.3.37 lacks `ext-pdo_sqlite`. They execute in CI (`qa` job on PHP 8.3 & 8.4).
- **Live PostgreSQL / MySQL migration lock & row-lock concurrency tests (NOT RUN locally)**: `pg_try_advisory_lock`, MySQL `GET_LOCK`, and the new `2026_01_01_000005` migration were verified statically and via in-memory/unit paths; live PostgreSQL/MySQL concurrent execution requires running CI (`postgres-migrations`) or a disposable DB container.
- **Live Redis server Lua test & Docker image build (NOT RUN in this session)**: `RedisRateLimiterStore` Lua execution was verified with an interface test double; live Redis `EVAL` and `docker buildx build` with PECL `redis` compilation remain to be executed against Docker daemon / hosted CI.
- **SQLite migration locking**: SQLite is single-file local storage and does not provide cross-host advisory locks; concurrent multi-process migrations are only locked on PostgreSQL (`pg_try_advisory_lock`) and MySQL (`GET_LOCK`).
- **PHP-level `LocalStorageDriver` TOCTOU boundary**: PHP symlink/realpath checks prevent logical escape and casual symlink traversal, but cannot provide kernel-level TOCTOU immunity if untrusted OS processes share write access to the storage directory.
- **Distributed scheduler & memory queue**: `ScheduleRegistry` overlap locks rely on a shared `LockProvider` (or single scheduler instance); `InMemoryQueueDriver` remains process-local with no durability across restarts or replicas.
- **Argon2id migration**: Deferred as a separate opt-in decision; bcrypt currently enforces a strict 72-byte cap with no silent truncation.
