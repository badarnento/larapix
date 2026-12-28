# Larapix — Final Engineering Challenges (WHY-Based Review & Remediation)

Date: 2026-12-28  
Scope: Independent source-code verification of all 10 WHY-based architectural, concurrency, security, runtime, and Docker challenges, minimal targeted remediation, and live local verification across PHP 8.3, PHP 8.4, SQLite, PostgreSQL 16, Redis 7, FrankenPHP Worker, and PHP-FPM + Nginx.

---

## 1. Priority Summary

| Priority | Challenge | Confirmed Defect / Risk | Status |
| --- | --- | --- | --- |
| **P0** | **#1 CI & Release Stability** | (a) `tests/Integration/DatabaseAndMigrationTest.php` still asserted `5` migrations instead of `6`, and migration #6 omitted `dropIndex()` before `dropColumn()` (breaking SQLite rollback); (b) `docker/Dockerfile` referenced Alpine-only `$PHPIZE_DEPS` under `set -eux` on Debian Bookworm (`unbound variable`), breaking `frankenphp` and `php-fpm` Docker builds. | **Fixed & locally verified** (hosted GitHub Actions CI run pending push) |
| **P0** | **#2 PHP-FPM Network Security** | `php-fpm` listened on TCP `0.0.0.0:9000` with no `listen.allowed_clients` while attached to the shared `data` network, exposing unauthenticated FastCGI directly to compromised `postgres`/`redis` containers. | **Fixed & live-verified** (Unix socket `0660`, `TCP_LISTEN_LINES=0`) |
| **P0** | **#7 Absolute Session Expiration** | `RefreshTokenService::issueForUser()` computed `max($ttl, $this->maxLifetimeSeconds)`, allowing a longer idle TTL to silently override a shorter configured absolute session lifetime. | **Fixed & regression-tested** |
| **P1** | **#3 OTP Concurrency** | Row-level `FOR UPDATE` on `credentials.auth_otps` locked zero rows when no OTP existed yet for an email hash, allowing two simultaneous first-time requests to bypass cooldown and race on insert. | **Fixed & live PostgreSQL-verified** |
| **P1** | **#4 Refresh Token Replay** | Default `AUTH_REFRESH_REUSE_GRACE_SECONDS=30` gave an attacker a 30-second non-revoking replay window; an off-by-one (`$elapsed <= 0`) also allowed same-second replays even when set to `0`. | **Fixed & regression-tested** (`0s` strict default, `<= 10s` strict-env cap) |
| **P1** | **#5 Last Administrator Protection** | `RbacService` and `UserService` checked `countActiveUsersWithPermission('roles.manage')` inside separate transactions without a shared privilege-mutation lock, allowing two concurrent admins to demote/deactivate each other leaving zero active admins. | **Fixed & live PostgreSQL-verified** |
| **P1** | **#6 Rate Limiter Atomicity** | `CacheRateLimiterStore::withLock()` silently fell back to unlocked `get()` + `put()` when a cache backend did not implement `LockProvider`, enabling silent bypass of security throttles under concurrency. | **Fixed & regression-tested** (fails closed with `ConfigurationException`) |
| **P1** | **#8 Scheduler Isolation** | `ScheduleRegistry::runIsolated()` silently executed tasks unguarded when `withoutOverlapping` was enabled without a `LockProvider` cache backend. | **Fixed & regression-tested** (fails closed: logs error and skips) |
| **P1** | **#9 Runtime Timeout & Memory Safety** | `request_terminate_timeout = 65s` exceeded Nginx `fastcgi_read_timeout = 60s`, allowing PHP-FPM to commit mutations after Nginx already returned `504`. Live multi-minute HTTP soak testing had not been executed. | **Timeout ordering fixed (`55s < 58s < 60s`)**; 500-req in-process worker probe + Redis reconnect verified; multi-minute live HTTP soak test remains **unverified** |
| **P2** | **#10 Docker & Dependency Maintenance** | Nginx base image was still `nginx:1.27-alpine` with an unnecessary `/var/run` mkdir; `php-fpm` used `www-data` (UID 33) while `frankenphp` used `larapix` (UID 1000). | **Fixed & live-built** (`nginx:1.28-alpine`, unified UID/GID `1000`, minimal writable dirs) |

---

## 2. Challenge-by-Challenge Analysis & Fixes

### Challenge 1 — CI & Release Stability (P0)
- **Why pre-fix was unsafe**:
  1. `tests/Integration/DatabaseAndMigrationTest.php` asserted `toHaveCount(5)` after Wave 2 added a 6th migration (`2026_01_01_000005_add_session_hardening_and_token_history.php`), which was skipped on hosts lacking `ext-pdo_sqlite` but failed on PHP 8.3/8.4 CI where `pdo_sqlite` is installed. Additionally, migration #6 created an index on `absolute_expires_at` and dropped the column in `down()` without dropping the index first, failing SQLite rollback (`no such column` / index constraint).
  2. `docker/Dockerfile` ran `apt-get install ... $PHPIZE_DEPS` under `set -eux` in `frankenphp-ext-builder` and `fpm-ext-builder`. `$PHPIZE_DEPS` is defined only on Alpine PHP images, not Debian Bookworm, causing immediate build failure (`PHPIZE_DEPS: unbound variable`).
  - A release cannot be declared stable while its automated matrix (PHP 8.3, PHP 8.4, Docker image builds) is failing.
- **Fix applied**:
  - Named index `idx_refresh_sessions_absolute_expires_at` and dropped it before `dropColumn()` in `database/migrations/2026_01_01_000005_add_session_hardening_and_token_history.php` (`L20`, `L49`).
  - Updated `tests/Integration/DatabaseAndMigrationTest.php` (`L39`, `L44`, `L69`) to assert all 6 migrations including `refresh_token_history` creation and rollback.
  - Removed `$PHPIZE_DEPS` from both Debian builder stages in `docker/Dockerfile` (`L46`, `L113`); `pecl install redis` builds cleanly against Debian Bookworm headers.
- **Verification**: Full Pest suite (`118 passed, 0 skipped, 979 assertions`) passed on PHP 8.4.29 with `pdo_sqlite` + `ext-redis`; all 3 Docker targets (`frankenphp`, `php-fpm`, `nginx`) built cleanly locally. Hosted GitHub Actions CI still requires a push to verify on GitHub runners.

### Challenge 2 — PHP-FPM Network Security (P0)
- **Why pre-fix was unsafe**:
  - `docker/php-fpm/www.conf` bound `listen = 0.0.0.0:9000` with no `listen.allowed_clients`. Because `php-fpm` joined both `fpm` and `data` networks in `docker-compose.production.yml`, any container on `data` (e.g., a compromised `postgres` or `redis` container) could connect directly to `php-fpm:9000` and submit arbitrary FastCGI `SCRIPT_FILENAME` / `PHP_ADMIN_VALUE` payloads (remote code execution in the PHP container).
  - PHP-FPM's `listen.allowed_clients` directive only accepts exact IP addresses (not Docker dynamic subnet CIDRs), making IP allowlists brittle in container orchestration.
- **Fix applied**:
  - Switched PHP-FPM to a private shared Unix domain socket `listen = /run/php-fpm/php-fpm.sock` (`listen.owner = larapix`, `listen.group = larapix`, `listen.mode = 0660`) in `docker/php-fpm/www.conf` (`L6`), updated `docker/nginx/default.conf` (`L30`) to `fastcgi_pass unix:/run/php-fpm/php-fpm.sock;`, unified `php-fpm` user to UID/GID `1000:1000` (`larapix`) and added `nginx` user to GID `1000` (`larapix`) in `docker/Dockerfile`, removed `EXPOSE 9000`, mounted shared `larapix_fpm_socket:/run/php-fpm` in `docker-compose.yml`, and restricted `php-fpm` to `networks: [data]` and `nginx` to `networks: [default]` in `docker-compose.production.yml` (plus assertions in `.github/workflows/ci.yml`).
- **Verification**: Live container test ran `php-fpm` with `--network none`, confirmed `TCP_LISTEN_LINES=0`, socket `srw-rw---- 1 larapix larapix /run/php-fpm/php-fpm.sock`, `/fpm-ping` returning `pong`, and `nginx` serving `GET /api/v1/health` (`200 OK`) while blocking `/worker.php` and `/.env` (`404`).

### Challenge 3 — OTP Concurrency (P1)
- **Why pre-fix was unsafe**:
  - `SELECT ... FROM credentials.auth_otps WHERE email_hash = ? FOR UPDATE` locks zero rows when no record exists yet for an email address. Two simultaneous first-time `POST /api/v1/auth/send-otp` requests both observed `null`, bypassed the resend cooldown check, and raced to insert (risking duplicate OTP delivery or unhandled unique-constraint `500` errors).
- **Fix applied**:
  - In `app/Modules/Auth/Otp/DatabaseOtpRepository.php::issueIfAllowed()` (`L58`, `L74`), PostgreSQL now acquires a transaction-scoped advisory lock `SELECT pg_advisory_xact_lock(hashtext('larapix_otp'), hashtext(?))` keyed on `$emailHash` before checking cooldown/inserting (serializing concurrent requests even when 0 rows exist). On all drivers, the update is conditional (`expires_at <= ? OR resend_available_at <= ?`) and unique-constraint conflicts on insert cleanly return `false` (`OtpCooldownException`).
- **Verification**: Live PostgreSQL 16 concurrency test spawned two parallel PHP worker processes calling `issueIfAllowed()` simultaneously for a brand-new email hash: `PG_CONCURRENT_OTP=BLOCKED,ISSUED,` (strictly one issued, one cooldown-blocked, zero 500s).

### Challenge 4 — Refresh Token Replay (P1)
- **Why pre-fix was unsafe**:
  - Default `AUTH_REFRESH_REUSE_GRACE_SECONDS=30` meant an attacker replaying a stolen previous refresh token within 30 seconds of a legitimate rotation received `401` without triggering session revocation, hiding the compromise. Additionally, `RefreshTokenService` checked `$elapsed <= max(0, $this->reuseGraceSeconds)`, so even at `0` a same-second replay (`$elapsed === 0`) satisfied `0 <= 0` and skipped revocation.
- **Fix applied**:
  - Changed default `AUTH_REFRESH_REUSE_GRACE_SECONDS` from `30` to **`0`** across `config/auth.php` (`L31`), `app/Modules/Auth/RefreshTokens/RefreshTokenService.php` (`L32`), `app/Modules/Auth/AuthServiceProvider.php` (`L140`), `.env.example` (`L82`), and `docker-compose.yml` (`L34`).
  - Added hard production cap (`> 10` rejected at boot outside `local`/`testing`) in `AuthServiceProvider.php` (`L236`).
  - Fixed the `0 <= 0` off-by-one in `RefreshTokenService.php` (`L141`, `L219`, `L243`) so `reuseGraceSeconds <= 0` always revokes immediately on any reuse. No second successor token branch is ever minted.
- **Verification**: Regression tests in `tests/Feature/FinalSecurityHardeningTest.php` prove immediate same-second revocation at default `0s` grace, rejection of `> 10s` in strict environments, and opt-in grace behavior in `tests/Feature/AuthAndUserFeatureTest.php`.

### Challenge 5 — Last Administrator Protection (P1)
- **Why pre-fix was unsafe**:
  - Checking `countActiveUsersWithPermission('roles.manage') <= 1` inside separate transactions without a shared serialization lock allowed two concurrent admins (A and B) to read `count = 2` under `READ COMMITTED` snapshot isolation and simultaneously demote or deactivate each other, committing a state with zero active administrators.
- **Fix applied**:
  - Added `lockPrivilegeMutation(): void` to `app/Modules/Auth/RbacRepositoryInterface.php` and implemented it in `app/Modules/Auth/Rbac/DatabaseRbacRepository.php` (`L319`) using `SELECT pg_advisory_xact_lock(716420194)` on PostgreSQL (and `SELECT id FROM permissions WHERE slug = 'roles.manage' FOR UPDATE` on MySQL).
  - Invoked `lockPrivilegeMutation()` at the start of the transaction in `RbacService::syncUserRoles()` (`L95`), `RbacService::syncRolePermissions()` (`L148`), and `UserService::guardAgainstAdminLockout()` (`L137`).
- **Verification**: Live PostgreSQL 16 concurrency test spawned two parallel PHP processes simultaneously demoting Admin A and Admin B: `PG_CONCURRENT_LAST_ADMIN=DEMOTED,LOCKOUT_BLOCKED,` (strictly one succeeded, the second threw `LastAdminLockoutException`, preserving at least one active admin).

### Challenge 6 — Rate Limiter Atomicity (P1)
- **Why pre-fix was unsafe**:
  - `CacheRateLimiterStore::withLock()` checked `if ($store instanceof LockProvider)` and otherwise silently executed `$callback()` without any lock. Any custom or misconfigured cache store lacking `LockProvider` silently degraded into race-prone `get()` + `put()` lost increments, weakening brute-force protection.
- **Fix applied**:
  - Hardened `core/Services/CacheRateLimiterStore.php` (`L166`, `L173`) to fail closed by throwing `ConfigurationException` whenever `CacheManager` is absent or the configured store does not implement `Illuminate\Contracts\Cache\LockProvider`. (`FileStore` and `ArrayStore` both implement `LockProvider`.)
- **Verification**: Regression test in `tests/Feature/FinalSecurityHardeningTest.php` passes a non-`LockProvider` cache store and proves `ConfigurationException` is thrown instead of running unlocked.

### Challenge 7 — Absolute Session Expiration (P0)
- **Why pre-fix was unsafe**:
  - `RefreshTokenService::issueForUser()` calculated `$absoluteExpiresAt = $now + max($ttl, $this->maxLifetimeSeconds)`. Whenever an operator configured a shorter absolute lifetime than idle TTL (e.g. `AUTH_REFRESH_MAX_LIFETIME_SECONDS=120` with `AUTH_REFRESH_TTL_SECONDS=600`), `max()` silently discarded the shorter absolute lifetime and extended the session to `600s`.
- **Fix applied**:
  - Changed `app/Modules/Auth/RefreshTokens/RefreshTokenService.php` (`L45-L49`) to `$absoluteExpiresAt = $now + max(60, $this->maxLifetimeSeconds)` and `$effectiveExpiresAt = min($idleExpiresAt, $absoluteExpiresAt)`, keeping `rotate()` capped by `min($candidateExpiry, $record->absoluteExpiresAt)` (`L117-L118`).
- **Verification**: Regression test in `tests/Feature/FinalSecurityHardeningTest.php` configures `ttlSeconds=600` and `maxLifetimeSeconds=120` and verifies both `expiresAt` and `absoluteExpiresAt` are strictly bounded to `<= now + 120`.

### Challenge 8 — Scheduler Isolation (P1)
- **Why pre-fix was unsafe**:
  - `ScheduleRegistry::runIsolated()` executed the task callback unguarded whenever `$withoutOverlapping === true` but `$this->cache === null` or the cache store did not implement `LockProvider`, enabling overlapping concurrent executions despite explicit opt-in isolation.
- **Fix applied**:
  - Updated `extensions/Scheduler/ScheduleRegistry.php::runIsolated()` (`L87-L108`) to fail closed: when `withoutOverlapping` is `true` and no `LockProvider` cache backend is available, it logs an error and returns `false` without executing the callback.
- **Verification**: Regression test in `tests/Feature/FinalSecurityHardeningTest.php` proves a `withoutOverlapping: true` task with `cache: null` is skipped (0 executions) while a `withoutOverlapping: false` task still executes normally.

### Challenge 9 — Runtime Timeout & Memory Safety (P1)
- **Why pre-fix was unsafe**:
  - `docker/php-fpm/www.conf` set `request_terminate_timeout = 65s` while `docker/nginx/default.conf` set `fastcgi_read_timeout 60s`. If a request hung at 61 seconds, Nginx returned `504 Gateway Timeout` to the client while PHP-FPM kept running for another 4 seconds and could still commit database writes, causing client retries to duplicate mutations.
  - Additionally, sustained worker memory stability had not been stress-probed live.
- **Fix applied**:
  - Strictly ordered timeouts: `docker/php-fpm/production.ini` `max_execution_time = 55` (`L9`) < `docker/php-fpm/www.conf` `request_terminate_timeout = 58s` (`L18`) < `docker/nginx/default.conf` `fastcgi_read_timeout 60s` (`L32`).
- **Verification & Honest Boundaries**:
  - **Verified locally**: 500-request in-process FrankenPHP Worker loop probe with mixed `200`, `404`, and `500` exception paths (`WORKER_MEM_START_KB=9264.2`, `WORKER_MEM_END_KB=9295.3`, delta `31.1 KB`); live Redis 7 atomic Lua counter (`1,2,3`) + forced disconnect recovery (`PING=OK`); DB transaction rollback on worker reset (`DatabaseAndMigrationTest`).
  - **Still unverified**: Multi-minute high-concurrency live HTTP soak test (e.g., `k6`/`wrk` against multi-worker FrankenPHP and PHP-FPM + Nginx containers under real PostgreSQL/Redis traffic).

### Challenge 10 — Docker & Dependency Maintenance (P2)
- **Why pre-fix was unsafe / outdated**:
  - `nginx:1.27-alpine` was behind the current stable `nginx:1.28-alpine` branch; `docker/Dockerfile` created an unused `/var/run` directory in the `nginx` stage; `php-fpm` ran as `www-data` (UID 33) while `frankenphp` ran as `larapix` (UID 1000).
- **Fix applied**:
  - Upgraded `docker/Dockerfile` (`L163`) to `nginx:1.28-alpine`, unified `php-fpm` to `larapix` (`1000:1000`), kept `/etc/nginx/conf.d` and `/app/public` read-only (`root:root`), and restricted writable runtime paths strictly to `/var/cache/nginx` and `/run/php-fpm` (`0750 root:larapix`).
- **Verification**: Live `docker buildx build` produced `larapix-verify-frankenphp` (`634MB`), `larapix-verify-php-fpm` (`526MB`), and `larapix-verify-nginx` (`62.1MB`), all verified end-to-end; temporary verification images were removed after testing.

---

## 3. Actual Verification Results Summary

| Check | Environment | Result |
| --- | --- | --- |
| `composer qa` (validate, Pint, PHPStan L8, Pest) | Local PHP 8.3 (no `pdo_sqlite`/`ext-redis`) | **PASS** — PHPStan 212 files / 0 errors; Pest 115 passed, 3 skipped, 958 assertions |
| Full Pest suite (incl. SQLite migrations + Redis) | Newly built `larapix-verify-frankenphp` (PHP 8.4.29 ZTS) | **PASS** — **118 passed, 0 skipped, 979 assertions** |
| Live PostgreSQL 16 concurrency & rollback probe | `local-postgres` (`postgres:16`, ephemeral DB) | **PASS** — 6 migrations up/down (`master.external_keep` preserved), concurrent 1st-time OTP (`BLOCKED,ISSUED`), concurrent mutual last-admin demotion (`DEMOTED,LOCKOUT_BLOCKED`) |
| Live Redis 7 Lua & reconnect probe | Ephemeral `redis:7-alpine` | **PASS** — Lua hits `1,2,3`, post-disconnect `PING=OK` |
| 500-request Worker memory stability probe | In-process `FrankenPhpWorkerRuntime` (200/404/500 mix) | **PASS** — `9264.2 KB -> 9295.3 KB` (`+31.1 KB` delta) |
| Live Docker builds (`frankenphp`, `php-fpm`, `nginx`) | Local Docker Buildx | **PASS** — all 3 targets built (`634MB`, `526MB`, `62.1MB`) |
| Live FrankenPHP Worker HTTP smoke test | `larapix-verify-frankenphp` | **PASS** — `/api/v1/health` `200`, `/index.php` `404`, `/worker.php` `404` |
| Live PHP-FPM (`--network none`) + Nginx Unix-socket test | `larapix-verify-php-fpm` + `larapix-verify-nginx` | **PASS** — `TCP_LISTEN_LINES=0`, socket `0660 larapix:larapix`, `/fpm-ping` `pong`, `/api/v1/health` `200`, `/worker.php` `404`, `/.env` `404` |
| Dev & Prod Docker Compose validation | `docker compose config` + JSON assertions | **PASS** — dev valid, prod negative fails, prod positive assertions pass |
| Hosted GitHub Actions CI run | GitHub Runners | **Unverified until pushed** |
| Multi-minute high-concurrency live HTTP soak test | Multi-worker container load generator (`k6`/`wrk`) | **Unverified** (recommended before high-traffic production promotion) |
