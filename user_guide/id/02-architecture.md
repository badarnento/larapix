# 2. Arsitektur, Lifecycle & Keamanan Worker

> [← Mulai Cepat](01-getting-started.md) · [English](../en/02-architecture.md) · [Berikutnya: Modul & Database →](03-modules-and-database.md)

Larapix menerapkan arsitektur modular yang pragmatis dan ringan: modul CRUD sederhana tetap ringkas dan cepat ditulis, sementara batas dependensi dan keamanan worker persisten tetap terjaga ketat.

---

## 1. Struktur Folder

```text
my-api/
├── app/
│   └── Modules/
│       ├── Health/               # Probe liveness & readiness (aktif)
│       ├── Auth/                 # JWT, RefreshTokens/, Rbac/, Otp/, Http/ (aktif)
│       ├── User/                 # CRUD user berpaginasi & credential provider (aktif)
│       ├── AuditTrails/          # Audit logging asinkron via transactional outbox (aktif, opt-in per modul)
│       ├── Codebook/             # Data referensi & lookup bersama (nonaktif default)
│       └── SystemSettings/       # Pengaturan dinamis bertipe/terenkripsi (nonaktif default)
├── artisan                       # Entry point CLI (`php artisan`)
├── bootstrap/
│   ├── app.php                   # Composition root aplikasi
│   ├── providers.php             # Core service provider (Logging, Database, Cache, Security)
│   ├── modules.php               # Daftar manifest modul terdaftar
│   ├── extensions.php            # Daftar extension opsional
│   └── runtime.php               # Resolver HTTP runtime
├── config/                       # app, audit, auth, cache, database, features, http, logging, modules, runtime
├── core/                         # Kernel platform (`Larapix\Core\*`)
│   ├── Application/              # Application, Lifecycle, Container, Config, Env, EventDispatcher, Uuid
│   ├── Console/                  # ConsoleKernel & command bawaan
│   ├── Contracts/                # Interface stabil milik core
│   ├── Database/                 # DatabaseManager, SchemaResolver, Migration, MigrationRunner, SeederRunner
│   ├── Extension/                # ExtensionManager & base class extension
│   ├── Http/                     # HttpKernel, Router, ApiResponse, PageParams, FormRequest, Middleware/
│   ├── Module/                   # ModuleManager, ModuleDiscovery, ModuleDependencyResolver, ModuleManifest
│   ├── Runtime/                  # SingleRequestRuntime, FrankenPhpWorkerRuntime, RuntimeManager, router.php
│   └── Services/                 # CacheManager, RateLimiter stores, LoggerFactory, Security adapters
├── database/
│   ├── migrations/               # Migrasi inti (schema, users, RBAC, refresh sessions, OTP, tabel audit)
│   └── seeders/                  # Seeder idempoten role & permission RBAC
├── docker/                       # Multi-stage Dockerfile + frankenphp/, php-fpm/, nginx/
├── extensions/                   # 4 extension opsional (OFF default): Filesystem, Queue, Redis, Scheduler
├── public/                       # Web document root SAJA (`index.php`, `worker.php`)
├── routes/                       # `api.php` (metadata root) & `console.php` (command CLI & jadwal cron)
├── scripts/                      # `setup.php`, `benchmark.php`, `http-benchmark.lua`
├── storage/                      # `app/`, `cache/`, `framework/cache/`, `logs/`
├── tests/                        # Unit, Integration, Feature, Architecture, Runtime, Fixtures
└── user_guide/                   # Panduan developer ini (EN + ID)
```

---

## 2. 13 Tahap Lifecycle Deterministik

Setiap entry point (`public/index.php`, `public/worker.php`, `artisan`) mem-boot `Application::boot(RuntimeMode $mode)` melalui 13 tahap terurut (`Http`, `Console`, `QueueWorker`, atau `Scheduler`):

1. `EnvironmentInitialization` — memuat `.env` melalui `EnvLoader` (variabel env OS/platform tetap dipertahankan).
2. `ConfigurationLoading` — memuat cache `config.php` bila tersedia atau `config/*.php`, mengatur timezone, dan memvalidasi `config/runtime.php`.
3. `ContainerInitialization` — mendaftarkan singleton inti (`Application`, `ContainerAdapter`, `ConfigInterface`, `ResettableRegistry`, `ModuleManager`, `ExtensionManager`).
4. `CoreServiceRegistration` — mendaftarkan `RequestContext`, `EventDispatcher` (dengan dukungan `prependWildcard()`), `ValidatorFactory`, `Router`, `ResponseEmitter`, `LoggerInterface`, `ExceptionRenderer`, dan `HttpKernel`.
5. `FeatureConfigurationLoading` — membaca `config/features.php`.
6. `ModuleDiscovery` — memuat cache `modules.php` atau manifest dari `bootstrap/modules.php` (plus auto-discovery opsional / `extra.larapix.modules` Composer).
7. `ExtensionDiscovery` — mengumpulkan deskriptor extension terdaftar.
8. `DependencyValidation` — memvalidasi urutan topologi modul, dependensi hilang/nonaktif, siklus dependensi, kompatibilitas runtime extension, serta ketersediaan ekstensi PHP yang dibutuhkan.
9. `ProviderRegistration` — mendaftarkan provider inti (`Logging`, `Database`, `Cache`, `Security`).
10. `ModuleRegistration` — memuat config & mendaftarkan `ServiceProvider` modul aktif sesuai urutan dependensi.
11. `ExtensionRegistration` — memasang guard untuk extension nonaktif dan mendaftarkan extension aktif yang cocok dengan `RuntimeMode`.
12. `RuntimeInitialization` — pada mode `Http`, memuat cache `routes.php` atau file `routes.php` milik modul + `routes/api.php`.
13. `ApplicationReady` — menjalankan `boot()` pada seluruh provider inti, modul, dan extension aktif.

---

## 3. Kontrak Respons JSON Terstandarisasi

Selalu kembalikan respons melalui `Larapix\Core\Http\ApiResponse`:

- `ApiResponse::success($data, 'Message', 200, $meta, $requestId)`
- `ApiResponse::created($data, 'Created', $requestId)` → HTTP `201`
- `ApiResponse::paginated($items, $total, $page, 'Message', $requestId)` → menyertakan `meta.pagination`
- `ApiResponse::noContent($requestId)` → HTTP `204` dengan body kosong mutlak (RFC 9110)
- `ApiResponse::error('Message', 422, $errors, $requestId)` / `notFound()` / `unauthorized()` / `forbidden()`

Setiap respons HTTP membawa header `X-Request-Id` (UUID valid dari klien atau UUIDv7 baru).

---

## 4. Aturan Keamanan Worker Persisten (FrankenPHP)

Saat berjalan di **FrankenPHP Worker** (`public/worker.php`), aplikasi boot **satu kali** per proses worker dan melayani hingga `FRANKENPHP_MAX_REQUESTS` request sebelum didaur ulang dengan bersih:

- **Jangan pernah menyimpan state per-request di properti `static`** atau singleton tanpa mekanisme reset.
- Gunakan **`RequestContext`** untuk identitas user terautentikasi, request ID, alamat IP, dan user agent.
- Setiap singleton custom yang menyimpan state wajib mengimplementasikan `Larapix\Core\Contracts\ResettableInterface` dan didaftarkan ke `ResettableRegistry`.
- `HttpKernel::terminate()` selalu berjalan di blok `finally` setelah setiap request: memanggil `ResettableRegistry::resetAll()` (termasuk rollback transaksi DB yang bocor & pembersihan callback `afterCommit`), mengosongkan referensi controller di `Router`, dan memanggil `ContainerInterface::forgetScopedInstances()`. Jika proses cleanup gagal, worker langsung pensiun (`exit 1`) agar FrankenPHP menggantinya dengan proses baru yang bersih.

---

## 5. Batas Arsitektur (Dijaga Otomatis oleh Pest Arch)

Jalankan `php artisan test --testsuite=Architecture` untuk memverifikasi 9 aturan otomatis pada `tests/Architecture/CoreBoundariesTest.php`:

1. Semua file PHP di `core/`, `extensions/`, dan `app/` mendeklarasikan `declare(strict_types=1);`.
2. Namespace `Larapix\Core\Contracts` hanya berisi interface.
3. `Larapix\Core` tidak pernah mengimpor `App\*`, `Larapix\Extensions\*`, `Illuminate\Foundation`, atau `Illuminate\Support\Facades`.
4. `App\*` tidak pernah mengimpor `Illuminate\Foundation` atau `Illuminate\Support\Facades`.
5. Layer `App\Modules\*\Http` tidak pernah mengimpor Eloquent `Model`, Eloquent `Builder`, atau Query `Builder` secara langsung.
6. `App\Modules\Auth` tidak pernah bergantung langsung pada `App\Modules\User\UserModel` atau `EloquentUserRepository`.
7. `Larapix\Extensions` tidak pernah mengimpor `App\Modules` atau `Laravel Foundation`.
8. `App\Modules` tidak pernah mengimpor driver konkret extension (`LocalStorageDriver`, `PhpRedisClient`, dll.) — selalu inject interface-nya (`StorageInterface`, `RedisClientInterface`, `QueueDispatcherInterface`).
9. `Larapix\Core\Runtime` terisolasi dari modul bisnis dan extension.
