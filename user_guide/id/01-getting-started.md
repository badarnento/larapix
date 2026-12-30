# 1. Mulai Cepat & Cheat Sheet Laravel

> [← Indeks Panduan](../README.md) · [English](../en/01-getting-started.md) · [Berikutnya: Arsitektur →](02-architecture.md)

Larapix membantu kamu menjalankan backend API PHP dalam hitungan menit dengan pola kerja yang langsung terasa akrab bagi developer Laravel.

---

## 1. Prasyarat

- **PHP `^8.4`** (mendukung PHP `8.4+` dan `8.5+`)
- **Composer 2**
- **Ekstensi PHP wajib**: `ctype`, `fileinfo`, `json`, `mbstring`, `openssl`, `pdo`, `sodium`, `tokenizer`, `xml`
- **Driver PDO Database**:
  - `pdo_pgsql` untuk **PostgreSQL** (default)
  - `pdo_sqlite` untuk SQLite lokal (opsional) atau menjalankan suite Pest SQLite penuh
  - `pdo_mysql` untuk **MySQL / MariaDB**
  - `pdo_sqlsrv` untuk **SQL Server**
- **Opsional**: Docker & Docker Compose (untuk PostgreSQL, Redis, FrankenPHP Worker, atau PHP-FPM + Nginx)

---

## 2. Membuat & Menjalankan Proyek

```bash
composer create-project larapix/larapix my-api
cd my-api
```

`post-create-project-cmd` otomatis menjalankan `composer setup`:
- Menyalin `.env.example` → `.env` (izin aman `0600`)
- Membuat direktori `storage/{app,logs,cache,framework/cache}`
- Menghasilkan `APP_KEY` (32-byte `base64:`) dan `JWT_SECRET` (64 karakter hex)

Sesuaikan kredensial database di `.env` (default PostgreSQL), lalu jalankan:

```bash
php artisan migrate
php artisan db:seed
php artisan auth:create-admin --email=admin@example.com --name="Platform Admin" --password=ChangeMeNow123!
php artisan serve
```

> **Quick-start lokal tanpa server DB (SQLite, butuh `ext-pdo_sqlite`)**: set `DB_CONNECTION=sqlite` dan `DB_DATABASE=database/database.sqlite` di `.env`, jalankan `composer setup`, lalu jalankan `migrate`, `db:seed`, dan `serve`.

### Verifikasi API yang Berjalan

```bash
# Metadata service minimal (aman, tanpa membocorkan internal)
curl -s http://127.0.0.1:8400/

# Liveness probe (tanpa koneksi DB)
curl -s http://127.0.0.1:8400/api/v1/health

# Readiness probe (menjalankan SELECT 1 saat HEALTH_CHECK_DB=true)
curl -s http://127.0.0.1:8400/api/v1/health/ready
```

### Login & Uji Endpoint Terproteksi

```bash
# Login (transport cookie default memeriksa Origin terhadap APP_URL / CORS_ALLOWED_ORIGINS)
curl -i -c cookies.txt -X POST http://127.0.0.1:8400/api/v1/auth/login \
  -H "Origin: http://127.0.0.1:8400" \
  -H "Content-Type: application/json" \
  -d '{"email":"admin@example.com","password":"ChangeMeNow123!"}'

# Panggil /me menggunakan access_token
curl -s http://127.0.0.1:8400/api/v1/auth/me \
  -H "Authorization: Bearer <ACCESS_TOKEN>"

# Rotasi access + refresh token via HttpOnly cookie
curl -i -b cookies.txt -c cookies.txt -X POST http://127.0.0.1:8400/api/v1/auth/refresh \
  -H "Origin: http://127.0.0.1:8400"
```

---

## 3. Cheat Sheet Laravel → Larapix

Jika kamu sudah terbiasa dengan Laravel, ~90% konsepnya sama persis. Cukup pahami titik perbedaannya saja:

| Konsep | Laravel Full-Stack | Larapix |
| --- | --- | --- |
| **Kernel aplikasi** | `Illuminate\Foundation\Application` | Kernel independen `Larapix\Core\Application\Application` yang menyusun komponen `illuminate/*` terpilih |
| **Static Facades (`DB::`, `Cache::`, `Log::`, `Route::`)** | Aktif | **Dilarang.** Selalu gunakan Constructor Dependency Injection (`DatabaseManager`, `CacheInterface`, `LoggerInterface`, `ConfigInterface`) |
| **File route** | `Route::get(...)` global | Closure yang menerima `Router`: `return static function (Router $router): void { ... };` |
| **Database & Eloquent** | Eloquent ORM + Query Builder | **Eloquent & Query Builder yang sama** (koneksi lazy via `DatabaseManager`), ditambah `SchemaResolver` lintas-driver (`system`, `credentials`, `master`) |
| **Validasi** | `FormRequest` | **`FormRequest` yang sama** (`Larapix\Core\Http\FormRequest`) dengan respons JSON `422` terstandarisasi lewat `ApiResponse` |
| **Autentikasi** | Sanctum / Passport / Session | **JWT (`lcobucci/jwt`)** terikat sesi database stateful (`credentials.refresh_sessions`) + HttpOnly refresh cookie + RBAC ternormalisasi |
| **Format respons** | `response()->json(...)` | `ApiResponse::success()`, `created()`, `paginated()`, `noContent()`, `error()` + header `X-Request-Id` otomatis |
| **State per-request** | `request()`, `auth()->user()` | Inject `Request` dan `RequestContext` (`$context->user()`, `$context->requestId()`, `$context->ipAddress()`) |
| **Layanan opsional** | Aktif secara default | **4 extension** (`scheduler`, `filesystem`, `queue`, `redis`) dan **2 modul opsional** (`codebook`, `system_settings`) semuanya **OFF secara default** |
| **Frontend / Views** | Blade, Vite, Inertia | **Tidak ada** — murni backend API JSON |
