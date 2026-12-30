# 7. HTTP Runtime, Docker & Deployment Produksi

> [← Extension, CLI & QA](06-extensions-and-cli.md) · [English](../en/07-deployment-and-runtimes.md) · [Indeks Panduan ↑](../README.md)

---

## 1. Runtime HTTP Didukung & Port Khusus `84xx`

Ketiga runtime berbagi `HttpKernel`, `Router`, middleware stack, dan modul yang identik:

| Runtime | Entry Point | Port Default | Cocok Untuk | Perintah Jalankan |
| --- | --- | ---: | --- | --- |
| **PHP Built-in** | `public/index.php` | **`8400`** | Development lokal saja | `php artisan serve` |
| **FrankenPHP (Worker)** | `public/worker.php` | **`8410`** | API throughput tinggi persisten (`FRANKENPHP_WORKERS=1..N`) | `docker compose --profile frankenphp --profile postgres up -d --build` |
| **PHP-FPM + Nginx** | `public/index.php` | **`8420`** | Produksi FastCGI share-nothing klasik | `docker compose --profile fpm --profile postgres up -d --build` |

---

## 2. Arsitektur Docker Multi-Stage Terpadu

`docker/Dockerfile` membangun 3 target produksi dengan satu stage instalasi Composer bersama:
- **`frankenphp`** (`dunglas/frankenphp:1-php8.5.14-alpine`): user non-root `larapix` (UID/GID `1000:1000`), OPcache + JIT + preload, worker pool persisten (`FRANKENPHP_WORKERS`, `FRANKENPHP_MAX_REQUESTS=1000`), menghapus `public/index.php`, batas body `4MB`, dan timeout server terkonfigurasi.
- **`php-fpm`** (`php:8.4-fpm-bookworm`): user non-root `larapix`, hanya mendengarkan Unix socket mode `0660` `/run/php-fpm/php-fpm.sock` (tanpa port TCP `9000`), urutan timeout `max_execution_time = 55s` < `request_terminate_timeout = 58s`.
- **`nginx`** (`nginx:1.28-alpine`): container unprivileged yang hanya meneruskan `/index.php` ke Unix socket bersama (`fastcgi_read_timeout 60s`), terisolasi dari network internal `data`.

### Kompilasi Driver DB & Redis Kondisional (`DB_DRIVER` & `INSTALL_REDIS`)

`docker-compose.yml` memisahkan pilihan driver build (`DOCKER_DB_BUILD_DRIVER`, default mengikuti `DOCKER_DB_CONNECTION` / `DB_CONNECTION` = `pgsql`) dari koneksi runtime `DB_CONNECTION` (`pgsql` | `mysql` | `sqlite` — gunakan `DB_CONNECTION=mysql` untuk MariaDB). Build default **hanya** mengompilasi `pdo_pgsql` (melewati `pdo_mysql` dan PECL `redis`). Set `FEATURE_REDIS=true` (atau `--build-arg INSTALL_REDIS=true`) lalu build ulang saat mengaktifkan Redis.

### Perintah Development di Docker

```bash
# FrankenPHP Worker + PostgreSQL (+ opsional --profile redis)
docker compose --profile frankenphp --profile postgres up -d --build --wait
docker compose exec frankenphp php artisan migrate
docker compose exec frankenphp php artisan db:seed
docker compose exec frankenphp php artisan auth:create-admin --email=admin@example.com --password=ChangeMeNow123!
```

> `DB_HOST=127.0.0.1` untuk PHP lokal dipisahkan dari `DOCKER_DB_HOST=postgres` di Compose, sehingga satu `.env` bekerja mulus di lokal maupun Docker.

---

## 3. Deployment Produksi (`docker-compose.production.yml`)

Simpan file env rilis berizin `0600` di luar folder source code (atau suntikkan lewat secret manager / OS env platform — Larapix membaca variabel env OS secara native tanpa wajib ada file `.env`).

Variabel produksi wajib:
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://api.example.com`
- `APP_KEY=base64:...` (32 byte), `JWT_SECRET=...` (≥ 32 karakter untuk `HS256`)
- `DB_PASSWORD=...` (serta `REDIS_PASSWORD=...` bila `--profile redis` atau `FEATURE_REDIS=true` aktif)
- `CORS_ALLOWED_ORIGINS` eksplisit (jangan `*` bersama credentials) dan CIDR `TRUSTED_PROXIES`

```bash
docker compose --env-file "$RELEASE_ENV" \
  -f docker-compose.yml -f docker-compose.production.yml \
  --profile frankenphp --profile postgres up -d --build --wait
```

---

## 4. Checklist Kesiapan Produksi

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY` & `JWT_SECRET` kuat disuntikkan saat runtime (jangan pernah dibake ke image).
- [ ] Jalankan `php artisan optimize` saat startup rilis (direktori cache per-rilis bersifat ephemeral; jangan mount `/app/storage/framework/cache` lintas rilis).
- [ ] Aktifkan `HEALTH_CHECK_DB=true` dan arahkan readiness probe load balancer ke `/api/v1/health/ready` (gunakan `/api/v1/health` untuk liveness).
- [ ] Tetapkan `CORS_ALLOWED_ORIGINS` dan `TRUSTED_PROXIES` secara eksplisit (hanya CIDR reverse proxy/ingress).
- [ ] Untuk deployment multi-replica, aktifkan `FEATURE_REDIS=true` + `RATE_LIMIT_STORE=redis` (limiter Lua atomik + shared cache Codebook/SystemSettings) dan/atau rate limit di ingress.
- [ ] Jalankan `php artisan audit:work` sebagai worker terkelola (atau cron `--once`) jika ada modul opt-in `AuditTrails`.
- [ ] Jadwalkan `php artisan auth:prune-tokens --days=30` (dan `php artisan audit:prune` bila memakai AuditTrails).
- [ ] Terminasi TLS di ingress/reverse proxy dan ekspos **hanya** folder `public/` sebagai web document root.
