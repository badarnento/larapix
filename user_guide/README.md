# Larapix User Guide

Panduan ringkas **usage & architecture** untuk developer yang membangun API di atas proyek hasil `composer create-project larapix/larapix`.

---

## 1. Quick Start

`composer create-project` sudah menjalankan `composer setup` secara otomatis (membuat `.env`, `APP_KEY`, `JWT_SECRET`, dan folder `storage/*`).

```bash
# 1. Atur koneksi DB di .env (default: PostgreSQL)
#    Opsional local tanpa DB server: set DB_CONNECTION=sqlite & DB_DATABASE=database/database.sqlite

# 2. Migrasi, seed RBAC default, dan buat akun admin pertama
php artisan migrate
php artisan db:seed
php artisan auth:create-admin --email=admin@example.com --password=ChangeMeNow123!

# 3. Jalankan server lokal (port default 8400)
php artisan serve
```

Cek health endpoint:
```bash
curl -s http://127.0.0.1:8400/api/v1/health
curl -s http://127.0.0.1:8400/api/v1/health/ready
```

---

## 2. Arsitektur Ringkas & Peta Folder

Larapix adalah API-first starter berbasis komponen **Laravel Illuminate** terpilih tanpa `laravel/framework`, Blade, Vite, atau static Facades — berjalan di atas kernel independen (`Larapix\Core\Application\Application`) dengan **13-stage deterministic lifecycle** yang aman untuk **FrankenPHP Persistent Worker**, **PHP-FPM + Nginx**, dan **PHP Built-in Server**.

```text
app/Modules/       → Modul bisnis (Health, Auth, User, AuditTrails; opsional: Codebook, SystemSettings)
bootstrap/         → app.php, providers.php, modules.php, extensions.php
config/            → Konfigurasi aplikasi (app, auth, audit, cache, database, features, http, logging, runtime)
core/              → Kernel Larapix (Application, Http, Database, Module, Extension, Runtime, Services, Console)
database/          → Migrasi inti & seeder RBAC
extensions/        → 4 extension opsional (OFF default): scheduler, filesystem, queue, redis
public/            → index.php (FPM / Built-in) & worker.php (FrankenPHP Worker)
routes/            → api.php & console.php
tests/             → Unit, Integration, Feature, Architecture (Pest Arch), Runtime
docker/            → Multi-stage Dockerfile, Caddyfile, konfigurasi PHP-FPM & Nginx
```

### Perbedaan Utama dari Laravel Full-Stack
- **Tanpa Static Facades**: selalu gunakan Constructor Dependency Injection (`DatabaseManager`, `CacheInterface`, `ConfigInterface`, `LoggerInterface`, `RequestContext`, dll.).
- **Worker-Safe by Design**: jangan simpan state per-request di properti `static`. State request hidup di `RequestContext` dan otomatis di-reset pada `HttpKernel::terminate()` (termasuk rollback transaksi DB yang bocor).
- **Per-Schema Database (PostgreSQL & SQL Server)**: tabel dipisahkan berdasarkan schema logis via `SchemaResolver` (`system`, `credentials`, `master`), dan otomatis fallback ke nama tabel biasa pada **MySQL/MariaDB** dan **SQLite**.
- **Semua Fitur Opsional OFF by Default**: baik 4 extension (`FEATURE_*`) maupun modul `Codebook` / `SystemSettings` (`MODULE_*_ENABLED`) tidak dimuat sampai diaktifkan di `.env`.

---

## 3. Membuat Modul CRUD Baru

Default scaffold hanya membuat **3 file** (`module.php`, `routes.php`, `Http/<Name>Controller.php`). Tambahkan `FormRequest`, service, atau repository hanya bila dibutuhkan (atau pakai `--layered` untuk struktur hexagonal penuh):

```bash
php artisan make:module Product --register
php artisan make:request StoreProductRequest --module=Product
php artisan make:service ProductService --module=Product
php artisan make:repository Product --module=Product
php artisan make:migration create_products_table
```

Aturan batas arsitektur (diverifikasi otomatis oleh `tests/Architecture/CoreBoundariesTest.php`):
- Semua file PHP memakai `declare(strict_types=1);`.
- Layer `Http/` (`Controller`, `FormRequest`, `Middleware`) tidak boleh mengakses Eloquent `Model` atau `Query\Builder` secara langsung — lewatkan ke Service/Repository.
- Setiap mutasi data pada modul yang mengaktifkan `AuditTrails` wajib dibungkus dalam `$database->transaction(...)`.

---

## 4. Fitur Bawaan & Modul Opsional

### Auth, JWT & RBAC (`app/Modules/Auth/`)
- **JWT Access Token** (`lcobucci/jwt`, default 15 menit) terikat sesi stateful (`AUTH_STATEFUL_ACCESS_TOKEN=true`) untuk instant revocation.
- **HttpOnly Refresh Cookie** (`AUTH_REFRESH_TRANSPORT=cookie|body|both`) dengan in-place CAS rotation, strict `0s` replay revocation di production, batas sesi (`AUTH_MAX_SESSIONS=2`), serta `POST /api/v1/auth/logout` yang mendukung expired Bearer token.
- **OTP & Cloudflare Turnstile**: tersedia siap pakai, default OFF (`AUTH_OTP_ENABLED=false`, `AUTH_TURNSTILE_ENABLED=false`).
- **RBAC Middleware**: lindungi route dengan `['auth', 'role:admin']` atau `['auth', 'permission:users.read']`.

### AuditTrails (`app/Modules/AuditTrails/`)
- Opt-in per modul langsung di `module.php` (default `allow_audit_trail => false`):
  ```php
  'allow_audit_trail' => true,
  'audit_events' => ['created', 'updated', 'deleted', 'restored'],
  'audit_exclude' => ['secret_field'],
  ```
- Menulis ke `audit_outbox` secara atomik dalam transaksi bisnis yang sama, lalu diproses asinkron ke tabel append-only `audit_trails` lewat worker:
  ```bash
  php artisan audit:work            # worker berkelanjutan
  php artisan audit:work --once     # sekali jalan (cron)
  php artisan audit:failed          # inspeksi dead-letter
  php artisan audit:retry --all     # ulangi event gagal
  php artisan audit:prune --days=90 # retensi otomatis
  ```
- Endpoint read-only `GET /api/v1/audit-trails` dan `GET /api/v1/audit-trails/{id}` dilindungi `permission:audit_trails.read`.

### Modul Opsional: `Codebook` & `SystemSettings` (Default OFF)
Aktifkan secara independen di `.env` lalu jalankan `php artisan migrate && php artisan db:seed`:
```dotenv
MODULE_CODEBOOK_ENABLED=true          # system.codebook_sets & system.codebook_items
MODULE_SYSTEM_SETTINGS_ENABLED=true   # system.system_settings (typed + optional encryption)
```
- **Codebook**: referensi lookup (`codebook.read` / `codebook.manage`), mendukung urutan, status aktif, metadata JSON, dan cache lintas-worker (`php artisan codebook:cache-clear`).
- **SystemSettings**: konfigurasi dinamis (`settings.read` / `settings.manage`), validasi tipe ketat (`string|integer|float|boolean|json`), enkripsi opsional at-rest, blocklist rahasia bootstrap (`APP_KEY`, `JWT_SECRET`, `DB_PASSWORD`, dll.), endpoint publik terpisah `GET /api/v1/settings/public`, dan CLI `settings:get` / `settings:set` / `settings:cache-clear`.
- Menonaktifkan kembali modul tidak menghapus tabel maupun data eksisting.

### 4 Extension Opsional (Default OFF)
Aktifkan di `.env` sesuai kebutuhan: `FEATURE_SCHEDULER=true`, `FEATURE_FILESYSTEM=true`, `FEATURE_QUEUE=true`, `FEATURE_REDIS=true` (untuk distributed rate-limiting `RATE_LIMIT_STORE=redis` dan shared cache multi-replica).

---

## 5. Perintah CLI Penting

| Perintah | Fungsi |
| --- | --- |
| `php artisan serve` | Jalankan local dev server (`:8400`) |
| `php artisan migrate` / `migrate:status` / `migrate:rollback` | Kelola migrasi inti & modul aktif |
| `php artisan db:seed` | Seed role & permission RBAC default |
| `php artisan auth:create-admin --email= --password=` | Buat akun admin eksplisit |
| `php artisan auth:prune-tokens --days=30` | Bersihkan refresh session kedaluwarsa/dicabut |
| `php artisan module:list` / `route:list` / `extension:list` | Inspeksi modul, route, dan extension |
| `php artisan optimize` / `cache:clear` | Kompilasi & bersihkan cache config/modules/routes |
| `composer qa` | Jalankan `composer validate`, Pint, PHPStan Level 8, dan Pest |

---

## 6. Runtime & Docker Deployment

Setiap runtime punya port bawaan `84xx` terpisah agar tidak bentrok:
- **PHP Built-in (`php artisan serve`)**: `8400`
- **FrankenPHP Persistent Worker**: `8410` (`FRANKENPHP_WORKERS=1..N`)
- **PHP-FPM + Nginx (Unix socket)**: `8420`

```bash
# Development dengan FrankenPHP Worker + PostgreSQL
docker compose --profile frankenphp --profile postgres up -d --build --wait

# Development dengan PHP-FPM + Nginx + PostgreSQL
docker compose --profile fpm --profile postgres up -d --build --wait

# Production override (wajib set APP_URL, APP_KEY, JWT_SECRET, DB_PASSWORD, dan CORS_ALLOWED_ORIGINS)
docker compose --env-file "$RELEASE_ENV" -f docker-compose.yml -f docker-compose.production.yml \
  --profile frankenphp --profile postgres up -d --build --wait
```

Checklist produksi singkat:
- Set `APP_ENV=production`, `APP_DEBUG=false`, `HEALTH_CHECK_DB=true`, serta `CORS_ALLOWED_ORIGINS` dan `TRUSTED_PROXIES` eksplisit.
- Jalankan `php artisan optimize` saat release startup.
- Untuk multi-replica rate limiting, aktifkan `FEATURE_REDIS=true` + `RATE_LIMIT_STORE=redis` (build ulang image dengan `FEATURE_REDIS=true` agar `ext-redis` ter-compile).
- Jadwalkan `php artisan audit:work` (bila ada modul opt-in audit) dan `php artisan auth:prune-tokens --days=30`.
