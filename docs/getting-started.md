# Getting Started

This guide gets a local Larapix backend running in minutes and summarizes every key difference for developers coming from full-stack Laravel.

---

## 1. Prerequisites

- **PHP 8.4+** (`^8.4`, verified on PHP `8.4.29`, PHP `8.5.14`, and `dunglas/frankenphp:1-php8.5.14-alpine` Docker images)
- **Composer 2**
- Required PHP extensions: `ctype`, `fileinfo`, `json`, `mbstring`, `openssl`, `pdo`, `sodium`, `tokenizer`, `xml`
- Database PDO driver: `pdo_pgsql` for PostgreSQL (default); optional `pdo_sqlite` for opt-in local SQLite or direct SQLite PDO tests, or `pdo_mysql` for MySQL.
- Optional: **Docker** & **Docker Compose** (for PostgreSQL, Redis, FrankenPHP Worker, or PHP-FPM + Nginx)

---

## 2. Installation & Quick Start

```bash
# Recommended: scaffold a new project via Composer (automatically runs `composer setup`)
composer create-project larapix/larapix my-api
cd my-api

# Or when cloning directly from Git:
# composer install && composer setup

# Update DB_HOST / DB_USERNAME / DB_PASSWORD in .env for your PostgreSQL instance, then:
php artisan migrate
php artisan db:seed
php artisan serve
```

`.env.example` defaults to **PostgreSQL** (`DB_CONNECTION=pgsql`, `DB_DATABASE=larapix`) with per-schema isolation (`system`, `credentials`, `master`). `composer setup` preserves existing keys, initializes `storage/*`, and generates `APP_KEY` and `JWT_SECRET`.

> **Opt-in SQLite local quick-start (requires `ext-pdo_sqlite`)**: set `DB_CONNECTION=sqlite` and `DB_DATABASE=database/database.sqlite` in `.env` (or pass them via env vars before running `composer setup`) to initialize a local file-backed SQLite database automatically.

For Docker development, run `composer setup` after installing dependencies, then start FrankenPHP Worker and PostgreSQL together:

```bash
docker compose --profile frankenphp --profile postgres up -d --build --wait
docker compose exec frankenphp php artisan migrate
docker compose exec frankenphp php artisan db:seed
```

The Docker API listens on loopback port 8410. The following checks target the local PHP server on port 8400.

Verify the running API:

```bash
curl -i http://127.0.0.1:8400/api/v1/health
curl -i http://127.0.0.1:8400/api/v1/health/ready
```

Inspect registered modules, routes, and optional extensions:

```bash
php artisan module:list
php artisan route:list
php artisan extension:list
```

---

## 3. Provisioning Your First Administrator

`php artisan db:seed` seeds only the default RBAC roles (`admin`, `user`) and permissions — it never creates hardcoded credentials or elevates existing accounts. Provision an operator-owned admin explicitly:

```bash
php artisan auth:create-admin --email=admin@example.com --name="Platform Admin" --password=ChangeMeNow123!
```

Authenticate and call protected endpoints:

```bash
# Login -> returns access_token (JWT, 15m) + user summary, and sets HttpOnly cookie `larapix_rt` (14d)
# Note: in default `cookie` transport, Origin must match APP_URL or a trusted CORS origin (use AUTH_REFRESH_TRANSPORT=body for headerless native clients)
curl -i -c cookies.txt -X POST http://127.0.0.1:8400/api/v1/auth/login \
  -H "Origin: http://127.0.0.1:8400" \
  -H "Content-Type: application/json" \
  -d '{"email":"admin@example.com","password":"ChangeMeNow123!"}'

# Call /me with Bearer token
curl -s http://127.0.0.1:8400/api/v1/auth/me \
  -H "Authorization: Bearer <ACCESS_TOKEN>"

# Silent refresh using the HttpOnly cookie (Origin must match APP_URL or a trusted CORS origin)
curl -i -b cookies.txt -c cookies.txt -X POST http://127.0.0.1:8400/api/v1/auth/refresh \
  -H "Origin: http://127.0.0.1:8400"
```

---

## 4. Laravel to Larapix Cheat Sheet

If you already know Laravel, the mental model is 90% identical. Only these differences matter:

| Concept | Full Laravel | Larapix |
| --- | --- | --- |
| **Application Foundation** | `laravel/framework` (`Illuminate\Foundation\Application`) | Independent `Larapix\Core\Application\Application` composing individual `illuminate/*` packages |
| **Routing** | Static `Route::get(...)` facade | Instance-injected closure: `return static function (Router $router): void { $router->get(...); };` |
| **Config & DI** | Global `config()`, `app()` helpers | Constructor injection (`ConfigInterface`, `ContainerInterface`, `RequestContext`) |
| **Validation** | `Illuminate\Foundation\Http\FormRequest` | `Larapix\Core\Http\FormRequest` (same `rules()`, `authorize()`, `$request->validated()`) |
| **Database & Eloquent** | `DB::` / `Schema::` facades | Lazy `DatabaseManager` (`$this->database->boot()`), `$this->schema()` & `$this->table()` in `Migration`, `UsesSchema` trait on Models |
| **Migrations** | `Illuminate\Database\Migrations\Migration` | `Larapix\Core\Database\Migration` (driver-aware `credentials.*`, `master.*`, `system.migrations` on PostgreSQL; unqualified on SQLite/MySQL) |
| **JSON Responses** | `response()->json(...)` | `ApiResponse::success()`, `created()`, `paginated()`, `noContent()`, `error()`, `raw()` |
| **Auth** | Sanctum / Passport | Pure-PHP session-bound JWT (`lcobucci/jwt`) + HttpOnly cookie refresh sessions (`credentials.refresh_sessions` + `credentials.refresh_token_history`, in-place CAS rotation, strict `0s` replay revocation, bounded absolute expiry, `AUTH_MAX_SESSIONS=2`) + Origin guards + optional `user_id`-bound OTP/Turnstile + RBAC (`role:`, `permission:`) |
| **Feature Scope** | Blade, Vite, Sessions, Cookies loaded by default | API-only; 4 backend extensions (`scheduler`, `filesystem`, `queue`, `redis`) are OFF by default |
| **Worker Safety** | Requires Laravel Octane | Built into `HttpKernel::terminate()` + `ResettableRegistry` + `FrankenPhpWorkerRuntime` |
