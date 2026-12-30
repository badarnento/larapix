# Optional Backend Extensions

Larapix includes **4 optional backend extensions** under `extensions/`. All 4 are **disabled by default** in [config/features.php](../config/features.php) so lean API deployments pay zero boot or dependency overhead.

---

## 1. Strict OFF-by-Default Contract

When an extension is disabled (`enabled => false`):
- Its `register()` and `boot()` methods **never execute**.
- Its runtime services and listeners are **never initialized**.
- Attempting to resolve any of its advertised services from the container throws `Larapix\Core\Extension\ExtensionNotEnabledException` (rendered as `503 Service Unavailable` in production HTTP).
- Larapix never silently enables an extension merely because a class is referenced.

When an extension is enabled (`enabled => true`):
- Stage 8 (`DependencyValidation`) verifies extension dependencies, checks for cycles, validates `RuntimeMode` compatibility, and checks `requiredSymbols()` for extensions active in the current runtime (reporting the missing symbol and its installation requirement).

---

## 2. Available Extensions

| Extension | Folder | Default | Supported Runtimes | Built-In Drivers / Services | Optional Requirement |
| --- | --- | --- | --- | --- | --- |
| **`scheduler`** | `extensions/Scheduler/` | `false` | `console`, `scheduler` only *(never activates in HTTP)* | Built-in 5-field cron matcher (`SchedulerInterface`) | None |
| **`filesystem`** | `extensions/Filesystem/` | `false` | `http`, `console`, `queue_worker`, `scheduler` | `local` (`StorageInterface`); other drivers rejected fail-fast | Bind custom `StorageInterface` for S3/remote storage |
| **`queue`** | `extensions/Queue/` | `false` | `http`, `console`, `queue_worker`, `scheduler` | `sync`, `memory`, `database` (`system.queue_jobs`), `redis` (`QueueDispatcherInterface`, `QueueWorker`) | `QUEUE_DRIVER=redis` requires `FEATURE_REDIS=true` + `ext-redis` |
| **`redis`** | `extensions/Redis/` | `false` | `http`, `console`, `queue_worker`, `scheduler` | `PhpRedisClient` (`RedisClientInterface`) | PHP `ext-redis` (`php-redis`) |

---

## 3. Configuration & Activation

Enable only what your application needs in `.env`:

```dotenv
# Filesystem (path-traversal-hardened local storage driver built in)
FEATURE_FILESYSTEM=true
FILESYSTEM_DRIVER=local

# Queue (built-in drivers: sync | memory | database | redis)
FEATURE_QUEUE=true
QUEUE_DRIVER=database
QUEUE_MAX_ATTEMPTS=3
QUEUE_RETRY_BACKOFF_SECONDS=30
QUEUE_LOCK_TIMEOUT_SECONDS=120

# Scheduler (active only in Console / Scheduler runtimes — zero HTTP overhead)
FEATURE_SCHEDULER=true

# Redis (lazy TCP connection; opens only on first command)
FEATURE_REDIS=true
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
REDIS_DB=0
```

Inspect active vs. disabled status at any time:

```bash
php artisan extension:list
```

---

## 4. Usage Examples

### Filesystem (`StorageInterface`)
Inject `Larapix\Extensions\Filesystem\StorageInterface` (never `LocalStorageDriver` — enforced by Pest Arch):

```php
$storage->put('exports/report.csv', $csvContents);
$contents = $storage->get('exports/report.csv');
```

`LocalStorageDriver` normalizes paths and rejects `..` path-traversal attempts with `InvalidArgumentException`.

### Queue (`QueueDispatcherInterface` + `SerializableJobInterface` + `QueueWorker`)
- For `sync` / `memory` drivers, implement `Larapix\Extensions\Queue\JobInterface`.
- For persistent `database` (`system.queue_jobs` / `system.queue_failed_jobs`, migrated automatically via `php artisan migrate` when `FEATURE_QUEUE=true` and `QUEUE_DRIVER=database`) or `redis` (`FEATURE_REDIS=true`) drivers, implement `Larapix\Extensions\Queue\SerializableJobInterface` (`toPayload()` / `fromPayload()` — strict JSON-only, never PHP `unserialize()`).
- Process jobs via CLI when `FEATURE_QUEUE=true`:
  - `php artisan queue:work [--queue=default] [--once] [--max-jobs=0] [--sleep=2]`
  - `php artisan queue:failed [--queue=] [--limit=50]`
  - `php artisan queue:retry [--id=<ID> | --all] [--queue=default]`
- `QueueWorker` catches per-job exceptions, retries with exponential backoff (`database`) or re-enqueue (`redis`), records dead-letter entries with `Bearer` redaction, and runs `ResettableRegistry::resetAll()` + `forgetScopedInstances()` in `finally` after every job.

### Scheduler (`SchedulerInterface`)
Register cron tasks in `routes/console.php` using `$scheduler->call('prune-tokens', '0 3 * * *', ...)`. The scheduler registers its service in console and scheduler modes. HTTP boot still discovers its descriptor and evaluates the feature configuration.

### Redis (`RedisClientInterface`)
Inject `Larapix\Extensions\Redis\RedisClientInterface`. `PhpRedisClient` opens the TCP socket lazily on the first command (`get`, `set`, `delete`, `exists`, `ping`), keeping application bootstrap fast even when Redis is enabled. Outside `local`/`testing`, `RedisExtension::boot()` fails closed if `REDIS_PASSWORD` is empty.

---

## 5. Runtime State, Queue & Scheduler Semantics

After a successful boot, **installed** means registered in `bootstrap/extensions.php`, **enabled** means selected in feature configuration, and **active** means registered and booted for that runtime. A module requiring Scheduler can boot in Console or Scheduler mode with that feature enabled. HTTP boot rejects that dependency. Console `extension:list` reports the current console process. The optimizer validates its route cache for HTTP.

Sync dispatch executes immediately in the caller and propagates job failures. Memory dispatch stores FIFO objects per queue in one dispatcher. Restart loses pending jobs and replicas have independent queues. The worker removes each job before execution, logs a failed job and continues after reset. It provides no retry or delivery guarantee. Redis exposes a separate client and does not back either driver.

Scheduling checks five numeric fields in order, with all fields required to match. Supported fields use wildcards, numbers, lists, inclusive ranges, and bounded wildcard steps (`*/N`, anchored to field minimums so 1-based day-of-month and month fields follow standard cron semantics). Weekdays run from 0 (Sunday) to 6. Each `runDue()` call executes due callbacks synchronously. Tasks registered with `withoutOverlapping: true` acquire an atomic lock via a cross-process `LockProvider` cache store (`CacheManager` with `file` for single-node or a shared distributed lock provider) and **fail closed** (log an error and skip execution rather than running unguarded) whenever the cache store is missing, does not implement `LockProvider`, or is process-local `ArrayStore`. If post-task state reset (`ResettableRegistry::resetAll()`) fails, `ScheduleRegistry` releases the lock and propagates the exception to abort remaining tasks rather than running on corrupted state. Run one dedicated scheduler container for a workload, or back the lock with a shared distributed lock provider when running multiple scheduler replicas. There is no built-in daemon loop; invoke `php artisan schedule:run` from cron or your orchestrator's CronJob.
