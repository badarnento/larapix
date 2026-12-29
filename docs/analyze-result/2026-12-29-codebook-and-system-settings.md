# Implementation & Hardening Report: Built-In Codebook & SystemSettings Modules

Date: 2026-12-29 (Hardening pass completed 2026-12-30)

## 1. Summary

Implemented and hardened two independent, optional built-in starter modules in Larapix — **`Codebook`** (`app/Modules/Codebook/`) and **`SystemSettings`** (`app/Modules/SystemSettings/`) — both **disabled by default**, stored in the logical **`system`** database namespace, protected by explicit RBAC permissions, integrated with `AuditTrails` via transactional Eloquent outbox writes, and backed by race-safe shared caches.

## 2. Database & Multi-Driver Portability

- Reused Larapix's driver-aware `SchemaResolver::SYSTEM` abstraction (`core/Database/SchemaResolver.php` & `config/database.php`):
  - **PostgreSQL (`pgsql`)** & **SQL Server (`sqlsrv`)**: Native logical schema creation (`CREATE SCHEMA IF NOT EXISTS "system"` on PostgreSQL; `IF NOT EXISTS (SELECT 1 FROM sys.schemas WHERE name = N'system') EXEC(N'CREATE SCHEMA [system]')` on SQL Server) qualifying tables as `system.codebook_sets`, `system.codebook_items`, and `system.system_settings`.
  - **MySQL / MariaDB (`mysql`)** & **SQLite (`sqlite`)**: Transparent unqualified portable table names (`codebook_sets`, `codebook_items`, `system_settings`).
- Added module-owned migration discovery (`ModuleManifest::$migrations`, `ModuleManager::migrationPaths()`, and lazy path resolution in `MigrationRunner`):
  - Enabling a module includes its `database/migrations/` directory in `php artisan migrate`, `migrate:status`, and `migrate:rollback`.
  - Disabling a module unmounts its providers, routes, and CLI commands without dropping existing tables or data.
- Enabled `Illuminate\Database\DatabaseTransactionsManager` in `core/Database/DatabaseManager.php` (`inTransaction()` + `afterCommit()`, cleaned up on worker `reset()`).

## 3. Hardening Guarantees (Post-Audit Pass)

- **No stale-loader cache poisoning or public-revocation leakage (P1)**:
  - `GET /api/v1/settings/public` reads directly from `system_settings` (`is_public = true AND is_encrypted = false`) so revoking `is_public` takes effect immediately with zero stale-cache window.
  - `CodebookCache` and `SystemSettingsCache` capture the cache generation *before* calling `$loader`, write only to that captured generation key, and advance the generation atomically via `DatabaseManager::afterCommit()` (Redis Lua `SET/INCR` or FileStore `LockProvider::lock()->block()`), namespaced by `CACHE_PREFIX`.
- **No silent encryption downgrade (P1)**:
  - Omitting `is_encrypted` (HTTP) or `--encrypt` (CLI) during an update preserves the existing record's encryption flag inside the row-locked transaction.
  - Downgrading an encrypted setting to plaintext is rejected (`422` / `Command::INVALID`) unless explicitly confirmed (`allow_encryption_downgrade: true` via HTTP or `--allow-plaintext-downgrade` via CLI).
- **Transaction rollback safety (P2)**: Shared caches are bypassed whenever `DatabaseManager::inTransaction()` is `true`, and invalidations fire only on outermost commit (`afterCommit()`), preventing rolled-back provisional writes from poisoning shared caches.
- **Monotonic concurrency-safe revisions (P2)**: `SystemSettingsRepository::upsertLockedRaw()` locks existing rows with `FOR UPDATE` (`pgsql`/`mysql`/`mariadb`/`sqlsrv`) and uses a nested savepoint retry on concurrent first-time creation.
- **Audited parent-set deletion (P2)**: `CodebookRepository::deleteSet()` and `createItem()` lock the parent `codebook_sets` row (`FOR UPDATE`) so concurrent child inserts cannot be silently cascade-deleted without Eloquent `deleted` audit events.
- **Canonicalized bootstrap-secret blocklist (P2)**: `SystemSettingsService` canonicalizes camelCase boundaries, repeated separators, and `group` + `key` combinations before checking reserved infrastructure secrets (`app_key`, `jwt_secret`, `db_password`, `redis_password`, `turnstile_secret`, `aws_secret_access_key`, `encryption_key`, etc.).
- **Strict value-type contract (P2)**: Only `string` accepts `null`; CLI integer coercion enforces 64-bit signed range (`FILTER_VALIDATE_INT`); floats use lossless IEEE-754 `json_encode`; JSON preserves `{}` vs `[]` shape.
- **Strict CLI cache-clear options (P2)**: `settings:cache-clear` rejects providing only `--group` or only `--key` (`Command::INVALID`) without triggering a global invalidation.

## 4. Actual Verification Results

| Check | Environment | Result |
| --- | --- | --- |
| `composer validate --strict` | Host PHP 8.4 | Passed |
| `vendor/bin/pint --test` | Host PHP 8.4 | Passed (0 issues) |
| `vendor/bin/phpstan analyse` (Level 8) | Host PHP 8.4 | Passed (**268/268 files**, 0 errors) |
| `vendor/bin/pest` (Full suite — SQLite + Arch + Runtime) | FrankenPHP Alpine PHP 8.5.14 (`pdo_sqlite` enabled) | **142 passed, 2 skipped** (`ext-redis` opt-in), **1,427 assertions**, 0 failures |
| `tests/Architecture/CoreBoundariesTest.php` | Host PHP 8.4 & Container PHP 8.5.14 | 9/9 architecture boundary rules passed |
| Targeted live PostgreSQL 16 verification | `postgres:16` ephemeral DB | Verified default disabled state (`system` tables = `migrations` only), enabled migrations (`codebook_items`, `codebook_sets`, `migrations`, `system_settings`), RBAC seed, **4 parallel processes × 20 updates (`revision = 81/81`)**, outer transaction rollback cache isolation (`published`), CLI encryption preservation on omitted `--encrypt`, `audit:work --once` (`leaked = 0`), non-destructive disable preservation, and clean 10-migration rollback |
| Parallel FileStore cache invalidation | FrankenPHP Alpine PHP 8.5.14 (`FileStore`) | **40 parallel processes** bumping version from `1` reached **`41/41`** for both `CodebookCache` and `SystemSettingsCache` (0 lost increments) |

### Scope Notes
- The full Pest suite uses `phpunit.xml`'s SQLite `:memory:` configuration (several test fixtures rely on SQLite-specific setup/triggers). PostgreSQL 16 was verified through targeted live migrations, CLI, audit, rollback, and multi-process concurrency tests rather than running the SQLite-configured Pest suite verbatim against PostgreSQL.
- Live **Redis** parallel Lua bump execution, live **MySQL / Oracle MySQL**, and live **SQL Server** server executions were not run in this pass (Redis Lua script and SQL Server DDL were verified statically/unit-tested; MariaDB 13.0.2 and SQL Server grammar compilation were verified in the independent audit pass).
