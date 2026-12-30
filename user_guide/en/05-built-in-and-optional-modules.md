# 5. Built-In & Optional Modules: AuditTrails, Codebook & SystemSettings

> [← Authentication & Security](04-authentication-and-security.md) · [Bahasa Indonesia](../id/05-built-in-and-optional-modules.md) · [Next: Extensions, CLI & QA →](06-extensions-and-cli.md)

---

## 1. AuditTrails (`app/Modules/AuditTrails/`) — Enabled, Opt-In Per Module

Larapix ships an automatic, **asynchronous** audit logging module powered by the **Transactional Outbox Pattern**.

- **Opt-in per module**: `allow_audit_trail` defaults to `false` on every module — unaudited modules pay zero write overhead.
- **Zero model boilerplate**: no traits, observers, or manual logging calls needed on ordinary Eloquent models.
- **Strict transactional atomicity**: `AUDIT_REQUIRE_TRANSACTION=true` (default) enforces via priority-prepended wildcard listeners (`EventDispatcher::prependWildcard()`) that audited Eloquent mutations run inside `$database->transaction(...)` *before* business SQL executes.
- **Sensitive data scrubbing**: strips module `audit_exclude`, global secrets, `hash` / `*_hash`, nested sensitive keys in JSON-cast columns (while preserving plain-text `"{}"` vs `"[]"` diffs), `Bearer` tokens in attributes and HTTP metadata (`user_agent`, `ip_address`, `request_id`), and blocks sensitive primary keys unless the model defines a safe `auditEntityId(): string`.

### Enabling Auditing on a Module

Inside your module's `module.php`:

```php
return [
    'name' => 'orders',
    'enabled' => true,
    'allow_audit_trail' => true,
    'audit_events' => ['created', 'updated', 'deleted', 'restored'],
    'audit_exclude' => ['card_token', 'internal_pin'],
    // ...
];
```

### Worker & Operations CLI

```bash
php artisan audit:work [--once] [--batch=<N>] [--sleep=2] [--connection=]
php artisan audit:failed [--limit=50] [--connection=]
php artisan audit:retry [--id=<ID> | --all] [--connection=]
php artisan audit:prune [--days=90] [--outbox-days=7] [--connection=]
```

- Multi-worker safe claiming uses `FOR UPDATE SKIP LOCKED` (`pgsql`/`mysql`/`mariadb`) + unique per-claim **fencing tokens** (`<worker>:<uuidv7>`), preventing slow workers that lost their lease from overwriting processed rows.
- Delivery uses a normal `INSERT` inside a savepoint (never `INSERT IGNORE`) so only duplicate `event_id` is idempotent while genuine SQL errors enter exponential backoff retry and dead-letter (`failed`).
- Read-only HTTP API (protected by `auth` + `permission:audit_trails.read`):
  - `GET /api/v1/audit-trails` (`?module=`, `?entity_type=`, `?entity_id=`, `?event=`, `?actor_id=`, `?request_id=`, `?from=`, `?to=`)
  - `GET /api/v1/audit-trails/{id}`

---

## 2. Codebook (`app/Modules/Codebook/`) — Disabled by Default

Reusable reference data and lookup management (e.g., `order_status`, `payment_method`, `country`) under the **`system`** schema (`system.codebook_sets`, `system.codebook_items` on PostgreSQL/SQL Server; unqualified on MySQL/SQLite).

> Keep complex domain master entities (customers, products, invoices) in dedicated domain modules — use `Codebook` for flat lookup sets.

### Enable & Migrate

```dotenv
MODULE_CODEBOOK_ENABLED=true
```
```bash
php artisan migrate && php artisan db:seed
```

### API & CLI

| Method | Endpoint | Permission | Purpose |
| --- | --- | --- | --- |
| `GET` | `/api/v1/codebook/sets` | `codebook.read` | Paginated sets (`?is_active=`, `?search=`) |
| `GET` | `/api/v1/codebook/sets/{code}` | `codebook.read` | Set details + items (`?include_inactive=true`) |
| `GET` | `/api/v1/codebook/sets/{code}/items` | `codebook.read` | Cached items ordered by `sort_order, code` |
| `GET` | `/api/v1/codebook/sets/{code}/items/{itemCode}` | `codebook.read` | Single item lookup |
| `POST/PUT/DELETE` | `/api/v1/codebook/sets[/{code}]` | `codebook.manage` | Manage codebook sets (row-locked delete) |
| `POST/PUT/DELETE` | `/api/v1/codebook/sets/{code}/items[/{itemCode}]` | `codebook.manage` | Manage items (unique `(set_id, code)`) |

- **Worker-safe caching**: `CodebookCache` uses Redis Lua atomic generation increments (when `FEATURE_REDIS=true`) or `FileStore` `LockProvider` atomic increments namespaced by `CACHE_PREFIX`, bypasses cache inside active transactions, and invalidates via `afterCommit()`.
- **CLI**: `php artisan codebook:cache-clear [--set=<code>]`.
- Automatically audited via `AuditTrails` (`allow_audit_trail => true`).

---

## 3. SystemSettings (`app/Modules/SystemSettings/`) — Disabled by Default

Dynamic runtime/business settings under **`system.system_settings`** with strict value typing, public/private visibility, optional AES-256 encryption, `updated_by` & atomic `revision` tracking, and cross-worker cache invalidation.

### Enable & Migrate

```dotenv
MODULE_SYSTEM_SETTINGS_ENABLED=true
```
```bash
php artisan migrate && php artisan db:seed
```

### Security & Type Rules
- **Bootstrap secret blocklist**: rejects storing infrastructure secrets (`APP_KEY`, `JWT_SECRET`, `DB_PASSWORD`, `REDIS_PASSWORD`, `API_KEYS`, `TURNSTILE_SECRET`, cloud secrets, etc. — canonicalizing camelCase and separator variants) with `422`.
- **Strict value types (`value_type`)**:
  - `string` (nullable), `integer` (non-null 64-bit signed), `float` (non-null lossless IEEE-754), `boolean` (non-null), `json` (non-null object `{}` / array `[]`).
- **Encrypted settings**:
  - Cannot be marked `is_public = true` (`422`).
  - Omitting `is_encrypted` (HTTP) or `--encrypt` (CLI) during an update **preserves** encryption automatically. Downgrading to plaintext requires explicit confirmation (`allow_encryption_downgrade: true` or `--allow-plaintext-downgrade`).
  - Stored exclusively in `encrypted_value` (`value = NULL`), cached as ciphertext only, masked as `"[ENCRYPTED]"` in admin APIs and default `settings:get`, and excluded from `AuditTrails` (`audit_exclude => ['encrypted_value']`) while incrementing `revision` under row lock (`FOR UPDATE`).
- **Public endpoint**: `GET /api/v1/settings/public` (`throttle:60,60`) reads directly from the database (`is_public = true AND is_encrypted = false`) so revoking `is_public` takes effect immediately.

### API & CLI

| Method | Endpoint | Access | Purpose |
| --- | --- | --- | --- |
| `GET` | `/api/v1/settings/public` | Public (`throttle:60,60`) | Public, non-encrypted settings only |
| `GET` | `/api/v1/settings` | `auth` + `settings.read` | Paginated admin list (`?group=`, `?is_public=`) |
| `GET` | `/api/v1/settings/{group}/{key}` | `auth` + `settings.read` | Single setting (encrypted masked) |
| `PUT/DELETE` | `/api/v1/settings/{group}/{key}` | `auth` + `settings.manage` | Upsert / delete setting (audited + post-commit cache bump) |

```bash
php artisan settings:set app banner "Hello" --type=string --public
php artisan settings:set billing webhook_secret "whsec_123" --encrypt
php artisan settings:get billing webhook_secret [--decrypt]
php artisan settings:cache-clear [--group=<g> --key=<k>]
```

Disabling `Codebook` or `SystemSettings` later never drops existing tables or data.
