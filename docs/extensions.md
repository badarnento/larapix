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
- Stage 8 (`DependencyValidation`) verifies extension dependencies, checks for cycles, validates `RuntimeMode` compatibility, and checks `requiredSymbols()` (failing fast with the exact `composer require` command if an optional `suggest` package is missing).

---

## 2. Available Extensions

| Extension | Folder | Default | Supported Runtimes | Built-In Drivers / Services | Optional Requirement |
| --- | --- | --- | --- | --- | --- |
| **`scheduler`** | `extensions/Scheduler/` | `false` | `console`, `scheduler` only *(never activates in HTTP)* | Built-in 5-field cron matcher (`SchedulerInterface`) | None |
| **`filesystem`** | `extensions/Filesystem/` | `false` | `http`, `console`, `queue_worker`, `scheduler` | `local` (`StorageInterface`); other drivers rejected fail-fast | Bind custom `StorageInterface` for S3/remote storage |
| **`queue`** | `extensions/Queue/` | `false` | `http`, `console`, `queue_worker`, `scheduler` | `sync`, `memory` (`QueueDispatcherInterface`, `QueueWorker`); other drivers rejected fail-fast | Bind custom `QueueDispatcherInterface` for external brokers |
| **`redis`** | `extensions/Redis/` | `false` | `http`, `console`, `queue_worker`, `scheduler` | `PhpRedisClient` (`RedisClientInterface`) | PHP `ext-redis` (`php-redis`) |

---

## 3. Configuration & Activation

Enable only what your application needs in `.env`:

```dotenv
# Filesystem (path-traversal-hardened local storage driver built in)
FEATURE_FILESYSTEM=true
FILESYSTEM_DRIVER=local

# Queue (built-in drivers: sync | memory)
FEATURE_QUEUE=true
QUEUE_DRIVER=sync

# Scheduler (active only in Console / Scheduler runtimes — zero HTTP overhead)
FEATURE_SCHEDULER=true

# Redis (lazy TCP connection; opens only on first command)
FEATURE_REDIS=true
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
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

### Queue (`QueueDispatcherInterface` + `QueueWorker`)
Implement `Larapix\Extensions\Queue\JobInterface` and dispatch via `QueueDispatcherInterface`. `QueueWorker` catches per-job exceptions, logs failures, and runs `ResettableRegistry::resetAll()` in `finally` after every job.

### Scheduler (`SchedulerInterface`)
Register cron tasks in `routes/console.php` using `$scheduler->call('prune-tokens', '0 3 * * *', ...)`. The scheduler registers its service in console and scheduler modes. HTTP boot still discovers its descriptor and evaluates the feature configuration.

### Redis (`RedisClientInterface`)
Inject `Larapix\Extensions\Redis\RedisClientInterface`. `PhpRedisClient` opens the TCP socket lazily on the first command (`get`, `set`, `delete`, `exists`, `ping`), keeping application bootstrap fast even when Redis is enabled.
