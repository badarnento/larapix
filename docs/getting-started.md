# Getting Started

This guide gets a local Larapix backend running in minutes and summarizes every key difference for developers coming from full-stack Laravel.

---

## 1. Prerequisites

- **PHP 8.3+** (verified on PHP `8.3.37` and PHP `8.4` Docker images)
- **Composer 2**
- Required PHP extensions: `ctype`, `fileinfo`, `json`, `mbstring`, `openssl`, `pdo`, `tokenizer`, `xml`
- Database PDO driver: `pdo_pgsql` (default PostgreSQL), or `pdo_sqlite` / `pdo_mysql` / `pdo_sqlsrv`
- Optional: **Docker** & **Docker Compose** (for PostgreSQL, Redis, FrankenPHP, or PHP-FPM + Nginx)

---

## 2. Installation & Quick Start

```bash
# 1. Clone and install dependencies
git clone <repository-url> larapix
cd larapix
composer install

# 2. Create .env and generate APP_KEY + JWT_SECRET
composer setup

# 3. Start PostgreSQL (or set DB_CONNECTION=sqlite in .env for local SQLite)
docker compose --profile postgres up -d

# 4. Run database migrations & seed starter RBAC roles/permissions
php artisan migrate
php artisan db:seed

# 5. Explicitly provision your first administrator account
php artisan auth:create-admin --email=admin@example.com --password=ChangeMeNow123!

# 6. Start local development server
php artisan serve --host=127.0.0.1 --port=8400
```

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
curl -i -c cookies.txt -X POST http://127.0.0.1:8400/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email":"admin@example.com","password":"ChangeMeNow123!"}'

# Call /me with Bearer token
curl -s http://127.0.0.1:8400/api/v1/auth/me \
  -H "Authorization: Bearer <ACCESS_TOKEN>"

# Silent refresh using the HttpOnly cookie
curl -i -b cookies.txt -c cookies.txt -X POST http://127.0.0.1:8400/api/v1/auth/refresh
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
| **Auth** | Sanctum / Passport | Pure-PHP session-bound JWT (`firebase/php-jwt`) + HttpOnly cookie refresh sessions (`credentials.refresh_sessions`, in-place CAS rotation, 30s reuse grace, `AUTH_MAX_SESSIONS=2`) + optional OTP/Turnstile + RBAC (`role:`, `permission:`) |
| **Feature Scope** | Blade, Vite, Sessions, Cookies loaded by default | API-only; 4 backend extensions (`scheduler`, `filesystem`, `queue`, `redis`) are OFF by default |
| **Worker Safety** | Requires Laravel Octane | Built into `HttpKernel::terminate()` + `ResettableRegistry` + `FrankenPhpWorkerRuntime` |
