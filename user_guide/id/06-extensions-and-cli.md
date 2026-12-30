# 6. Extension Opsional, Perintah CLI & QA

> [← Modul Bawaan & Opsional](05-built-in-and-optional-modules.md) · [English](../en/06-extensions-and-cli.md) · [Berikutnya: Deployment & Runtime →](07-deployment-and-runtimes.md)

---

## 1. Extension Backend Opsional (`extensions/`)

Keempat extension **nonaktif secara default** di `config/features.php`. Extension nonaktif tidak pernah di-boot dan melempar `ExtensionNotEnabledException` jika di-resolve.

| Extension | Flag `.env` | Runtime Didukung | Interface untuk Inject | Catatan |
| --- | --- | --- | --- | --- |
| **`scheduler`** | `FEATURE_SCHEDULER=true` | `console`, `scheduler` saja | `SchedulerInterface` | Pencocok cron 5-field bawaan; `withoutOverlapping` memakai `LockProvider` atomik dan fail-closed bila tidak tersedia. Jalankan via `php artisan schedule:run` |
| **`filesystem`** | `FEATURE_FILESYSTEM=true` | Semua runtime | `StorageInterface` | Driver `local` bawaan dengan proteksi path-traversal (`FILESYSTEM_DRIVER=local`); driver tidak didukung ditolak fail-fast |
| **`queue`** | `FEATURE_QUEUE=true` | Semua runtime | `QueueDispatcherInterface` | Driver bawaan `sync`, `memory`, `database` (`system.queue_jobs`), dan `redis` (`QUEUE_DRIVER=...`); job persisten memakai `SerializableJobInterface` (JSON-only) |
| **`redis`** | `FEATURE_REDIS=true` | Semua runtime | `RedisClientInterface` | Butuh ekstensi PHP `ext-redis`; koneksi TCP lazy; mewajibkan `REDIS_PASSWORD` tidak kosong di luar `local`/`testing` |

Selalu inject **interface-nya** (`StorageInterface`, `RedisClientInterface`, `QueueDispatcherInterface`, `SchedulerInterface`), jangan pernah kelas driver konkretnya.

---

## 2. Referensi Perintah CLI (`php artisan`)

Larapix menyediakan **25 command default** ditambah **4 command modul opsional** (aktif otomatis saat `codebook` / `system_settings` diaktifkan):

| Perintah | Fungsi |
| --- | --- |
| `php artisan serve [--host=] [--port=]` | Jalankan server lokal PHP built-in (default `:8400`) |
| `php artisan key:generate [--force]` | Generate `APP_KEY` 32-byte `base64:` ke `.env` |
| `php artisan jwt:secret [--force]` | Generate `JWT_SECRET` 64-hex ke `.env` |
| `php artisan module:list` | Daftar modul, versi, status aktif/nonaktif, dan dependensi |
| `php artisan route:list` | Daftar route HTTP, middleware, dan controller action |
| `php artisan extension:list` | Daftar extension opsional, status config, dan dukungan runtime |
| `php artisan make:module <Name> [--register] [--layered] [--force]` | Generate modul 3 file (atau 6 file `--layered`) |
| `php artisan make:controller <Name> [--module=] [--force]` | Generate controller API |
| `php artisan make:request <Name> [--module=] [--force]` | Generate validator `FormRequest` |
| `php artisan make:service <Name> [--module=] [--force]` | Generate service bisnis |
| `php artisan make:repository <Name> [--module=] [--force]` | Generate interface repository + implementasi Eloquent |
| `php artisan make:migration <name> [--table=] [--schema=master]` | Generate migrasi portabel lintas-driver |
| `php artisan migrate` / `migrate:status` / `migrate:rollback [--step=]` | Kelola migrasi inti + migrasi modul aktif |
| `php artisan db:seed [--class=]` | Seed role & permission RBAC default |
| `php artisan auth:create-admin --email= [--name=] [--password=]` | Buat admin eksplisit (menolak menaikkan hak akun eksisting) |
| `php artisan auth:prune-tokens [--days=30]` | Bersihkan refresh session & OTP yang kedaluwarsa/dicabut |
| `php artisan audit:work [--once] [--batch=] [--connection=]` | Proses `audit_outbox` transaksional secara asinkron |
| `php artisan audit:failed` / `audit:retry` / `audit:prune` | Inspeksi, ulangi, dan pangkas riwayat audit |
| `php artisan codebook:cache-clear [--set=]` *(saat `codebook` aktif)* | Bersihkan cache Codebook lintas-worker |
| `php artisan settings:get` / `settings:set` / `settings:cache-clear` *(saat `system_settings` aktif)* | Baca, simpan, dan bersihkan cache SystemSettings |
| `php artisan queue:work` / `queue:failed` / `queue:retry` *(saat `FEATURE_QUEUE=true`)* | Proses antrean job, inspeksi dead-letter, dan ulangi job gagal |
| `php artisan optimize` / `cache:clear` | Kompilasi atau hapus cache `config.php`, `modules.php`, dan `routes.php` |
| `php artisan test [--testsuite=]` | Jalankan suite tes Pest |

---

## 3. Pipeline Quality Assurance

```bash
composer qa        # composer validate --strict + Pint + PHPStan Level 8 + Pest
composer lint      # vendor/bin/pint --test (PER-CS2.0 / PSR-12)
composer lint:fix  # vendor/bin/pint
composer analyse   # vendor/bin/phpstan analyse --memory-limit=512M (Level 8)
composer test      # vendor/bin/pest (Unit, Integration, Feature, Architecture, Runtime)
```

> Host tanpa `ext-pdo_sqlite` otomatis melewati tes database/modul berbasis SQLite sambil tetap menjalankan seluruh tes unit, fitur, keamanan, runtime, dan arsitektur in-memory. Jalankan di dalam Docker (image `frankenphp`) atau pasang `ext-pdo_sqlite` untuk mengeksekusi suite penuh.
