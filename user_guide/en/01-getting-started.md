# 1. Getting Started & Laravel Cheat Sheet

> [← Guide Index](../README.md) · [Bahasa Indonesia](../id/01-getting-started.md) · [Next: Architecture →](02-architecture.md)

Larapix gets an API-first PHP backend running in minutes while keeping a mental model that feels immediately familiar to Laravel developers.

---

## 1. Prerequisites

- **PHP `^8.4`** (supports PHP `8.4+` and `8.5+`)
- **Composer 2**
- **Required PHP extensions**: `ctype`, `fileinfo`, `json`, `mbstring`, `openssl`, `pdo`, `sodium`, `tokenizer`, `xml`
- **Database PDO driver**:
  - `pdo_pgsql` for **PostgreSQL** (default)
  - `pdo_sqlite` for opt-in local SQLite or full local Pest SQLite suites
  - `pdo_mysql` for **MySQL / MariaDB**
  - `pdo_sqlsrv` for **SQL Server**
- **Optional**: Docker & Docker Compose (for PostgreSQL, Redis, FrankenPHP Worker, or PHP-FPM + Nginx)

---

## 2. Creating & Starting Your Project

```bash
composer create-project larapix/larapix my-api
cd my-api
```

`post-create-project-cmd` runs `composer setup` automatically:
- Copies `.env.example` → `.env` (mode `0600`)
- Creates `storage/{app,logs,cache,framework/cache}`
- Generates a 32-byte `base64:` `APP_KEY` and a 64-hex-char `JWT_SECRET`

Configure your database credentials in `.env` (PostgreSQL is the default), then run:

```bash
php artisan migrate
php artisan db:seed
php artisan auth:create-admin --email=admin@example.com --name="Platform Admin" --password=ChangeMeNow123!
php artisan serve
```

> **Zero-server local SQLite quick-start** (requires `ext-pdo_sqlite`): set `DB_CONNECTION=sqlite` and `DB_DATABASE=database/database.sqlite` in `.env`, run `composer setup`, then run `migrate`, `db:seed`, and `serve`.

### Verify the Running API

```bash
# Service metadata (minimal, non-sensitive)
curl -s http://127.0.0.1:8400/

# Liveness probe (DB-free)
curl -s http://127.0.0.1:8400/api/v1/health

# Readiness probe (executes SELECT 1 when HEALTH_CHECK_DB=true)
curl -s http://127.0.0.1:8400/api/v1/health/ready
```

### Authenticate & Test Protected Endpoints

```bash
# Login (default cookie transport checks Origin against APP_URL / CORS_ALLOWED_ORIGINS)
curl -i -c cookies.txt -X POST http://127.0.0.1:8400/api/v1/auth/login \
  -H "Origin: http://127.0.0.1:8400" \
  -H "Content-Type: application/json" \
  -d '{"email":"admin@example.com","password":"ChangeMeNow123!"}'

# Call /me using the returned access_token
curl -s http://127.0.0.1:8400/api/v1/auth/me \
  -H "Authorization: Bearer <ACCESS_TOKEN>"

# Rotate access + refresh tokens via HttpOnly cookie
curl -i -b cookies.txt -c cookies.txt -X POST http://127.0.0.1:8400/api/v1/auth/refresh \
  -H "Origin: http://127.0.0.1:8400"
```

---

## 3. Laravel → Larapix Cheat Sheet

If you already know Laravel, ~90% of the concepts transfer directly. Only these differences matter:

| Concept | Full-Stack Laravel | Larapix |
| --- | --- | --- |
| **Application kernel** | `Illuminate\Foundation\Application` | Independent `Larapix\Core\Application\Application` composing individual `illuminate/*` packages |
| **Facades (`DB::`, `Cache::`, `Log::`, `Route::`)** | Enabled | **Forbidden.** Always inject services via constructor DI (`DatabaseManager`, `CacheInterface`, `LoggerInterface`, `ConfigInterface`) |
| **Route files** | Global `Route::get(...)` | Closure returning routes on `Router`: `return static function (Router $router): void { ... };` |
| **Database & Eloquent** | Eloquent ORM + Query Builder | **Same Eloquent & Query Builder** (lazy connection via `DatabaseManager`), plus driver-aware `SchemaResolver` (`system`, `credentials`, `master`) |
| **Validation** | `FormRequest` | **Same `FormRequest`** (`Larapix\Core\Http\FormRequest`) returning standardized `422` `ApiResponse` JSON envelopes |
| **Auth** | Sanctum / Passport / Sessions | Stateless-feel **JWT (`lcobucci/jwt`)** bound to stateful DB sessions (`credentials.refresh_sessions`) + HttpOnly refresh cookie + normalized RBAC |
| **Response format** | `response()->json(...)` | `ApiResponse::success()`, `created()`, `paginated()`, `noContent()`, `error()` + automatic `X-Request-Id` |
| **Per-request state** | `request()`, `auth()->user()` | Inject `Request` and `RequestContext` (`$context->user()`, `$context->requestId()`, `$context->ipAddress()`) |
| **Optional services** | Loaded by default | **4 extensions** (`scheduler`, `filesystem`, `queue`, `redis`) and **2 optional modules** (`codebook`, `system_settings`) are all **OFF by default** |
| **Frontend / Views** | Blade, Vite, Inertia | **None** — strictly API-first JSON backend |
