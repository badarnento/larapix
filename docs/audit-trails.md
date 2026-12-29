# Built-In AuditTrails Module

Larapix includes a built-in **`AuditTrails`** starter module (`app/Modules/AuditTrails/`) that provides automatic, opt-in, **asynchronous** audit logging using the **Transactional Outbox Pattern**.

- **Opt-in per module**: `allow_audit_trail` defaults to `false` on every module. Modules without audit configuration remain completely unaudited with zero write overhead.
- **Zero model boilerplate**: Business models do not need observers, interfaces, traits, or manual logging calls. Ownership is resolved automatically from each module's `module.php` directory.
- **Crash-safe & strictly asynchronous**: Audited Eloquent mutations must execute inside a database transaction (`AUDIT_REQUIRE_TRANSACTION=true` by default, enforced via priority-prepended wildcard listeners before any model observer can halt or business SQL executes) so events are written to `audit_outbox` atomically with the business mutation and delivered asynchronously into append-only `audit_trails` by a dedicated worker (`php artisan audit:work`).

> **Eloquent Event Scope**: Automatic capture listens to Eloquent model lifecycle events (`creating`/`created`, `updating`/`updated`, `deleting`/`deleted`, `restoring`/`restored`). Mass `Query\Builder::update()`/`delete()` queries bypass Eloquent model events by design and are not automatically audited.

---

## 1. Module-Level Configuration (`module.php`)

Configure auditing directly inside each module's `module.php` (never via a centralized entity map):

```php
<?php

declare(strict_types=1);

return [
    'name' => 'user',
    'version' => '1.0.0',
    'enabled' => true,

    'allow_audit_trail' => true,

    'audit_events' => [
        'created',
        'updated',
        'deleted',
        'restored',
    ],

    'audit_exclude' => [
        'password',
        'password_hash',
        'remember_token',
        'two_factor_secret',
    ],

    // dependencies, providers, routes...
];
```

### Validation Rules (Enforced During Module Discovery)
- `allow_audit_trail`: optional `bool`, defaults to `false`.
- `audit_events`: optional list of allowed lifecycle events — strictly `created`, `updated`, `deleted`, `restored` (explicit `null`, non-lists, associative arrays, and unknown event names fail fast during Stage 6 `ModuleDiscovery`). When `allow_audit_trail => true` and `audit_events` is omitted, all 4 events are enabled.
- `audit_exclude`: optional list of attribute names (must be a string list when provided; `null` and associative arrays are rejected) stripped before anything enters `audit_outbox` or `audit_trails`.
- Disabled modules (`enabled => false`) are never audited even if `allow_audit_trail => true`.
- The `audit_trails` module is prohibited from enabling `allow_audit_trail` (validated at discovery and enforced again at runtime against `audit_outbox` and `audit_trails` tables).
- Compiled module caches (`php artisan optimize`) preserve all audit manifest fields with zero per-request filesystem scanning.

---

## 2. Event Lifecycle & Transactional Outbox Architecture

```mermaid
sequenceDiagram
    participant App as Business Use Case
    participant DB as Database (Same Tx)
    participant Outbox as audit_outbox
    participant Worker as php artisan audit:work
    participant Trails as audit_trails (Append-Only)

    App->>DB: BEGIN
    App->>DB: INSERT / UPDATE / DELETE / RESTORE model
    DB-->>App: Eloquent lifecycle event
    App->>Outbox: INSERT sanitized event (UUIDv7 event_id, status=pending)
    App->>DB: COMMIT (or ROLLBACK both atomically)

    Worker->>Outbox: Recover stale leases (CAS on locked_at & locked_by)
    Worker->>Outbox: Claim batch (FOR UPDATE SKIP LOCKED + unique fencing token)
    Worker->>Trails: Lock lease, INSERT (savepoint duplicate check on event_id)
    Worker->>Outbox: Mark status=processed (guarded by status & fencing token)
```

### Captured Data
For every allowed event on an opted-in module's Eloquent model, `AuditModelEventListener` records:
- `module`: owning module name (resolved automatically by `AuditPolicyResolver`)
- `entity_type`: model class name
- `entity_id`: primary key value
- `event`: `created` | `updated` | `deleted` | `restored`
- `old_values` & `new_values`:
  - `created`: `old_values = []`, `new_values = sanitized attributes`
  - `updated`: **changed attributes only** (unchanged fields and excluded-only/timestamp-only touches are omitted)
  - `deleted`: `old_values = pre-deletion snapshot` (captured on `deleting`, so `deleted_at` reflects the pre-delete `null` state), `new_values = []`
  - `restored`: `old_values` & `new_values` capturing `deleted_at` (`previous -> null`) plus any additional dirty attributes persisted during `restore()`
- `actor_type` (`user` or `system`) & `actor_id`
- `occurred_at` (UTC timestamp)
- `request_id`, `ip_address`, `user_agent` (sanitized before enqueue when executed inside an HTTP request)

---

## 3. Worker Reliability, Concurrency & Crash Recovery

`AuditOutboxProcessor` guarantees durable asynchronous delivery without ever silently falling back to synchronous or in-memory execution:

1. **Multi-worker safe claiming & lease fencing**: Claims due `pending` rows atomically using `FOR UPDATE SKIP LOCKED` on PostgreSQL, MySQL, and MariaDB (and transactional updates on SQLite), assigning a unique per-claim fencing token (`<worker>:<uuidv7>`) in `locked_by`. Before inserting into `audit_trails` or updating `audit_outbox` (on both success and failure paths), the worker locks and re-verifies `status = 'processing' AND locked_by = <fencing_token>`, preventing a slow worker that lost its lease from overwriting another worker's progress or already-processed rows.
2. **Idempotency without silent error masking**: Both `audit_outbox.event_id` and `audit_trails.event_id` carry `UNIQUE` constraints. Delivery uses a normal `INSERT` inside a savepoint rather than `INSERT IGNORE`: only an existing `event_id` conflict is treated as idempotent success, while genuine SQL errors (data truncation, constraint violations, invalid types) fail and enter retry/dead-letter handling.
3. **Exponential backoff & dead-letter (`failed`)**: Failed deliveries increment `attempts`, record a sanitized `last_error`, and re-schedule with exponential backoff (`AUDIT_OUTBOX_RETRY_BACKOFF_SECONDS * 2^(attempts-1)`). After `AUDIT_OUTBOX_MAX_ATTEMPTS`, rows move to `status = 'failed'` for operator inspection and explicit retry.
4. **Crash recovery**: Stale `processing` rows whose `locked_at` exceeds `AUDIT_OUTBOX_LOCK_TIMEOUT_SECONDS` are reclaimed using compare-and-swap predicates (`status = 'processing'`, `locked_at <= cutoff`, exact `locked_by`) back to `pending` (or `failed` if attempts are exhausted).

---

## 4. Database Design & Configuration

Controlled via [config/audit.php](../config/audit.php) and `.env`:

```dotenv
AUDIT_DB_CONNECTION=               # Optional DB connection name (empty = default DB_CONNECTION)
AUDIT_DB_SCHEMA=                   # Optional PostgreSQL schema (empty = default schema; no separate DB required)
AUDIT_OUTBOX_TABLE=audit_outbox
AUDIT_TRAILS_TABLE=audit_trails
AUDIT_REQUIRE_TRANSACTION=true     # Enforce active DB transaction before audited model SQL runs
AUDIT_WORKER_BATCH_SIZE=100
AUDIT_OUTBOX_MAX_ATTEMPTS=5
AUDIT_OUTBOX_RETRY_BACKOFF_SECONDS=30
AUDIT_OUTBOX_LOCK_TIMEOUT_SECONDS=120
AUDIT_RETENTION_DAYS=90
AUDIT_OUTBOX_RETENTION_DAYS=7
```

- `audit_outbox` stores pending, processing, processed, and failed delivery records.
- `audit_trails` is strictly **append-only** (no `updated_at` column, no HTTP write/delete routes).
- Setting `AUDIT_DB_SCHEMA` on PostgreSQL allows future logical schema isolation or archival partitioning without changing application code.
- Setting `AUDIT_DB_CONNECTION` directs the audit migration (`audit_outbox` and `audit_trails`), model connection validation (resolving the `default` alias to the configured default connection name), outbox worker, and query repository to that connection so outbox rows are never stranded on an unwatched database.

---

## 5. Security & HTTP API

- **Sensitive data scrubbing**: `AuditAttributeSanitizer` combines each module's `audit_exclude`, `config/audit.php` `global_exclude`, `config/logging.php` `redacted_keys`, exact/suffix hash keys (`hash`, `*_hash`), sensitive substring matching (`password`, `secret`, `token`, `cookie`, `api_key`, `private_key`), cast-aware JSON decoding (preserving plain-text `"{}"` vs `"[]"` and JSON `{}` vs `[]` diffs while still redacting nested secrets), and inline `Bearer` token redaction across both model attributes and HTTP metadata (`user_agent`, `request_id`, `ip_address`) — preventing secrets from ever entering `audit_outbox` or `audit_trails`.
- **Primary-key protection**: If an opted-in model uses a sensitive or excluded column as its primary key, `AuditModelEventListener` refuses mutations before SQL runs unless the model exposes a non-sensitive identifier via `auditEntityId(): string`.
- **RBAC protection**: All HTTP endpoints require `auth` + `permission:audit_trails.read` (seeded for `admin`; denied with `403 Forbidden` for standard `user` accounts).
- **Read-only endpoints**:
  - `GET /api/v1/audit-trails` — paginated history supporting `?module=`, `?entity_type=`, `?entity_id=`, `?event=`, `?actor_id=`, `?request_id=`, `?from=`, `?to=`.
  - `GET /api/v1/audit-trails/{id}` — retrieve a single audit record.

---

## 6. CLI Commands

| Command | Purpose |
| --- | --- |
| `php artisan audit:work [--once] [--batch=<N>] [--sleep=2] [--max-batches=0] [--connection=<name>]` | Run the asynchronous outbox worker (`--once` for cron/one-shot processing; omits `--batch` to honor `AUDIT_WORKER_BATCH_SIZE`) |
| `php artisan audit:failed [--limit=50] [--connection=<name>]` | Inspect failed (`dead-letter`) outbox events and their sanitized errors |
| `php artisan audit:retry [--id=<ID> \| --all] [--connection=<name>]` | Re-queue failed outbox events back to `pending` |
| `php artisan audit:prune [--days=90] [--outbox-days=7] [--connection=<name>]` | Delete expired `audit_trails` history and old `processed` `audit_outbox` rows (requires positive integers `>= 1`; never deletes `pending`, `processing`, or `failed` rows) |
