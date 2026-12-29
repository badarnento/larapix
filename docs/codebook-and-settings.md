# Optional Built-In Modules: Codebook & SystemSettings

Larapix ships two independent, optional built-in starter modules — **`Codebook`** (`app/Modules/Codebook/`) and **`SystemSettings`** (`app/Modules/SystemSettings/`) — both **disabled by default** and stored under the logical **`system`** database namespace.

- **Independent opt-in**: Enable each module independently via `.env` (`MODULE_CODEBOOK_ENABLED=true` / `MODULE_SYSTEM_SETTINGS_ENABLED=true`) or its `module.php`.
- **Safe module-owned migrations**: Each module owns its `database/migrations/` directory declared in `module.php`. Running `php artisan migrate` executes migrations only for enabled modules. Disabling a module later stops mounting its routes, providers, and commands without ever dropping existing tables or data.
- **Portable across 4 database drivers**: Both modules reuse `SchemaResolver::SYSTEM`:
  - **PostgreSQL (`pgsql`)** & **SQL Server (`sqlsrv`)**: `system.codebook_sets`, `system.codebook_items`, `system.system_settings` (creating schema `system` automatically with driver-native DDL).
  - **MySQL / MariaDB (`mysql`)** & **SQLite (`sqlite`)**: unqualified portable table names `codebook_sets`, `codebook_items`, `system_settings`.

---

## 1. Enabling & Migrating

```dotenv
# Enable either module independently in .env
MODULE_CODEBOOK_ENABLED=true
MODULE_SYSTEM_SETTINGS_ENABLED=true
```

Then run standard migrations and seed permissions:

```bash
php artisan migrate
php artisan db:seed
```

To inspect module status:

```bash
php artisan module:list
php artisan route:list
```

---

## 2. Codebook (`app/Modules/Codebook/`)

Shared reference data and lookup management for simple enumerations/dictionaries (e.g., `order_status`, `payment_method`, `country`, `document_type`).

> **Boundary Guidance**: Use `Codebook` for flat, reusable lookup sets. Do not collapse complex domain master entities (customers, products, invoices, chart of accounts) into generic Codebook rows.

### Tables (`system` schema)
- **`codebook_sets`**: `id`, `code` (unique), `name`, `description`, `is_active`, `metadata` (JSON), timestamps.
- **`codebook_items`**: `id`, `set_id` (FK → `codebook_sets.id` cascade), `code` (unique per `set_id`), `label`, `description`, `sort_order`, `is_active`, `metadata` (JSON), timestamps. Indexed on `(set_id, is_active, sort_order, code)`.

### HTTP Endpoints
| Method | Endpoint | Permission | Purpose |
| --- | --- | --- | --- |
| `GET` | `/api/v1/codebook/sets` | `codebook.read` | Paginated list of sets (`?is_active=`, `?search=`) |
| `GET` | `/api/v1/codebook/sets/{code}` | `codebook.read` | Get set details + items (`?include_inactive=true`) |
| `GET` | `/api/v1/codebook/sets/{code}/items` | `codebook.read` | Cached lookup of set items ordered by `sort_order, code` |
| `GET` | `/api/v1/codebook/sets/{code}/items/{itemCode}` | `codebook.read` | Lookup a single item |
| `POST` | `/api/v1/codebook/sets` | `codebook.manage` | Create codebook set |
| `PUT` | `/api/v1/codebook/sets/{code}` | `codebook.manage` | Update codebook set |
| `DELETE` | `/api/v1/codebook/sets/{code}` | `codebook.manage` | Delete codebook set (and its items) |
| `POST` | `/api/v1/codebook/sets/{code}/items` | `codebook.manage` | Create item inside set |
| `PUT` | `/api/v1/codebook/sets/{code}/items/{itemCode}` | `codebook.manage` | Update item |
| `DELETE` | `/api/v1/codebook/sets/{code}/items/{itemCode}` | `codebook.manage` | Delete item |

### Caching & CLI
- Lookups use `CodebookCache` backed by **Redis** (atomic Lua generation increment) when `FEATURE_REDIS=true`, or Larapix's shared `CacheInterface` (`FileStore` with `LockProvider` atomic generation increment), namespaced by `CACHE_PREFIX` — never stale per-worker static arrays.
- Readers capture the cache generation *before* querying the database and bypass shared cache while inside an active DB transaction; writes advance the generation strictly via `DatabaseManager::afterCommit()` so neither overlapping stale readers nor rolled-back outer transactions can poison cached lookups.
- Deleting a set locks the parent set row (`FOR UPDATE` on `pgsql`/`mysql`/`sqlsrv`) alongside `createItem()` so concurrent child inserts cannot be silently cascade-deleted without Eloquent audit events.
- CLI: `php artisan codebook:cache-clear [--set=<code>]`.

---

## 3. SystemSettings (`app/Modules/SystemSettings/`)

Dynamic application/business runtime settings with strict value typing, public/private visibility, optional at-rest encryption, actor tracking (`updated_by`), and cross-worker invalidation.

> **Security Rule**: Never store bootstrap or infrastructure secrets (`APP_KEY`, `JWT_SECRET`, `DB_PASSWORD`, `REDIS_PASSWORD`, `API_KEYS`, cloud secrets, etc.) in `SystemSettings`. `SystemSettingsService` enforces a fail-closed blocklist rejecting reserved infrastructure keys with `422`.

### Table (`system` schema)
- **`system_settings`**: `id`, `group`, `key` (unique `(group, key)`), `value` (plaintext serialized; `NULL` when encrypted), `encrypted_value` (AES-256-CBC ciphertext via `EncrypterInterface`; `NULL` when unencrypted), `value_type` (`string|integer|float|boolean|json`), `description`, `is_public`, `is_encrypted`, `revision`, `updated_by`, timestamps. Indexed on `(is_public, group)`.

### Value Types & Validation
- `string`: strict string (or `null`)
- `integer`: strict non-null 64-bit signed integer (rejects booleans, floats, `null`, and out-of-range strings such as `9223372036854775808` via CLI)
- `float`: strict non-null finite float/int serialized losslessly via IEEE-754 round-trip encoding (`json_encode`)
- `boolean`: strict non-null boolean via API (`true`/`false`/`1`/`0` accepted via CLI)
- `json`: strict non-null JSON object/array preserving `{}` vs `[]` shape distinction

### Security Guarantees
- **Public isolation**: `GET /api/v1/settings/public` (rate-limited `throttle:60,60`) reads directly from the database (`is_public = true AND is_encrypted = false`) so revoking `is_public` takes effect immediately with zero stale-cache window. Private and encrypted settings are never exposed.
- **Bootstrap secret blocklist**: `SystemSettingsService` canonicalizes camelCase, repeated separators, and `group` + `key` combinations to reject reserved infrastructure secrets (`app_key`, `jwt_secret`, `db_password`, `redis_password`, `api_keys`, `turnstile_secret`, cloud secrets, etc.) with `422`.
- **Encrypted settings**:
  - Cannot be marked `is_public = true` (rejected with `422`).
  - Omitting `is_encrypted` (HTTP) or `--encrypt` (CLI) during an update **preserves** the setting's existing encryption mode inside the row-locked transaction. Downgrading an encrypted setting to plaintext is rejected (`422`) unless explicitly confirmed (`allow_encryption_downgrade: true` via API or `--allow-plaintext-downgrade` via CLI).
  - Concurrent updates lock the row (`FOR UPDATE` on `pgsql`/`mysql`/`sqlsrv`) with savepoint retry on concurrent first-time insert so `revision` increments monotonically without lost updates.
  - Stored exclusively in `encrypted_value` (never `value`) using `EncrypterInterface`, cached as ciphertext only (namespaced by `CACHE_PREFIX` with atomic post-commit generation invalidation), and decrypted in memory only on internal `SystemSettingsService::get()`.
  - Masked as `"[ENCRYPTED]"` in administrative HTTP responses and in `php artisan settings:get` unless `--decrypt` is explicitly passed.
  - `encrypted_value` is excluded in `module.php` (`audit_exclude`), while `revision` increments atomically on every update so `AuditTrails` always logs *who* rotated the secret and *when* without ever storing plaintext or ciphertext in `audit_outbox` or `audit_trails`.

### HTTP Endpoints
| Method | Endpoint | Access | Purpose |
| --- | --- | --- | --- |
| `GET` | `/api/v1/settings/public` | Public (`throttle:60,60`) | Retrieve public, non-encrypted settings |
| `GET` | `/api/v1/settings` | `auth` + `settings.read` | Paginated admin list (`?group=`, `?is_public=`; encrypted masked) |
| `GET` | `/api/v1/settings/{group}/{key}` | `auth` + `settings.read` | View single setting (encrypted masked) |
| `PUT` | `/api/v1/settings/{group}/{key}` | `auth` + `settings.manage` | Upsert typed setting (audited + cache invalidated) |
| `DELETE` | `/api/v1/settings/{group}/{key}` | `auth` + `settings.manage` | Delete setting (audited + cache invalidated) |

### CLI Commands
| Command | Purpose |
| --- | --- |
| `php artisan settings:get <group> <key> [--decrypt]` | Read a setting (masked if encrypted unless `--decrypt` is passed) |
| `php artisan settings:set <group> <key> <value> [--type=string] [--public\|--private] [--encrypt\|--allow-plaintext-downgrade] [--description=]` | Upsert a typed setting with `updated_by=cli` (preserves encryption/visibility when omitted) |
| `php artisan settings:cache-clear [--group=<g> --key=<k>]` | Clear cached settings across workers (`--group` and `--key` must be passed together, or omit both to invalidate all) |

---

## 4. AuditTrails Integration

Both `Codebook/module.php` and `SystemSettings/module.php` opt in via `allow_audit_trail => true` (`created`, `updated`, `deleted`) and execute every Eloquent write inside `$database->transaction(...)`. Whenever `AuditTrails` is enabled, all administrative mutations are automatically recorded through the Transactional Outbox without coupling either module to `AuditTrails` internals.
