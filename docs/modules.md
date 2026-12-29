# Application Modules & Database Architecture

Larapix modules follow a clean, flat Laravel-inspired structure: start with **3 files**, and add `FormRequest`, persistence, or services only when a feature needs them.

---

## 1. Built-In Starter Modules

Larapix ships with **3 core API starter modules** registered in [bootstrap/modules.php](../bootstrap/modules.php):

| Module | Directory | Responsibility |
| --- | --- | --- |
| **`Health`** | `app/Modules/Health/` | 3-file liveness (`GET /api/v1/health`, DB-free) and readiness (`GET /api/v1/health/ready`, optional `HEALTH_CHECK_DB=true` `SELECT 1` probe). |
| **`Auth`** | `app/Modules/Auth/` | Session-bound JWT access tokens (`15m`, `AUTH_STATEFUL_ACCESS_TOKEN=true`), `credentials.refresh_sessions` + `credentials.refresh_token_history` in-place CAS rotation with strict `0s` replay revocation, bounded absolute expiry & `AUTH_MAX_SESSIONS=2` eviction, HttpOnly refresh cookie (`larapix_rt`) + Origin guards on issuance and consumption, opt-in `user_id`-bound OTP & Turnstile (OFF by default), RBAC (`roles`, `permissions`, `role:`, `permission:` with serialized last-admin locking), `change-password`, `logout`, `logout-all`, `auth:create-admin`, and `auth:prune-tokens`. |
| **`User`** | `app/Modules/User/` | Paginated User CRUD protected by RBAC (`users.read`, `users.write`, `users.delete`), single-lookup race-safe `update()`, default least-privilege `user` role assignment, opt-in audit manifest (`allow_audit_trail: false` by default), and `UserCredentialsProviderInterface` implementation for `Auth`. |
| **`AuditTrails`** | `app/Modules/AuditTrails/` | Opt-in per-module automatic Eloquent audit logging via Transactional Outbox (`audit_outbox` → async `php artisan audit:work` → append-only `audit_trails`), protected by `permission:audit_trails.read`. See [Built-In AuditTrails Module](audit-trails.md). |

**Full API starter** is the default explicit list in `bootstrap/modules.php`. **Minimal API** keeps just the Health manifest in that list. Keep automatic directory and Composer discovery off for an explicit list. Restore the Auth and User entries together to enable the full starter. Rebuild compiled caches and restart persistent workers after editing manifests. Minimal apps can skip the starter RBAC seeder and Auth commands.

---

## 2. Scaffolding a New Module

Generate a minimal 3-file module and auto-register it in `bootstrap/modules.php`:

```bash
php artisan make:module Product --register
```

Creates:

```text
app/Modules/Product/
├── Http/
│   └── ProductController.php
├── module.php
└── routes.php
```

Verify immediately:

```bash
php artisan module:list
php artisan route:list
```

Need a deeper hexagonal tree upfront for a complex domain? Pass `--layered`:

```bash
php artisan make:module Billing --layered --register
```

### Module Manifest (`module.php`)

Minimal manifest:

```php
<?php

declare(strict_types=1);

return [
    'name' => 'product',
    'routes' => __DIR__ . '/routes.php',
];
```

Full manifest with explicit dependencies and service providers:

```php
<?php

declare(strict_types=1);

use App\Modules\User\UserServiceProvider;

return [
    'name' => 'user',
    'version' => '1.0.0',
    'enabled' => true,
    'dependencies' => [
        'database',
        'auth',
    ],
    'providers' => [
        UserServiceProvider::class,
    ],
    'routes' => __DIR__ . '/routes.php',
];
```

`dependencies` accepts core capabilities (`core`, `http`, `database`, `cache`, `logging`), other module names, or **active** extension names for the target runtime (`queue`, `redis`, `filesystem`, `scheduler`). Circular, missing, disabled, or runtime-incompatible dependencies fail fast at Stage 8 (`DependencyValidation`).

---

## 3. Driver-Aware Per-Schema Database Architecture

Larapix defaults to **PostgreSQL** with logical schema isolation managed by `Larapix\Core\Database\SchemaResolver`:

| Logical Schema | Default Physical Schema | Purpose |
| --- | --- | --- |
| `SchemaResolver::SYSTEM` | `system` | Infrastructure metadata (`system.migrations`) |
| `SchemaResolver::CREDENTIALS` | `credentials` | Identity, RBAC & sessions (`users`, `roles`, `permissions`, `role_permissions`, `user_roles`, `refresh_sessions`, `refresh_token_history`, `auth_otps`) |
| `SchemaResolver::MASTER` | `master` | Business & master data tables for your application modules |

### Database support matrix

| Driver | Status | Scope |
| --- | --- | --- |
| **PostgreSQL (`pgsql`)** | **Primary (default & CI-verified)** | Qualified schemas (`system`, `credentials`, `master`), migrations, RBAC seed, admin provisioning, session queries, rollback preserving external tables, and Docker Compose worker smoke tests. |
| **SQLite (`sqlite`)** | **Testing & opt-in local (CI-verified)** | `:memory:` Pest suite, opt-in local file setup (`composer setup`), unqualified tables, foreign keys, CRUD, transaction rollback, and migration rollback. |
| **MySQL (`mysql`)** | **Compatible (unqualified tables)** | Supported via `illuminate/database` with automatic unqualified table fallback; add a dedicated MySQL CI service before promoting MySQL workloads to production. |

### Driver-specific naming
- On **PostgreSQL (`pgsql`)** (when `DB_SCHEMAS_ENABLED=true`):
  - `$database->table(SchemaResolver::MASTER, 'products')` resolves to `master.products`.
  - `MigrationRunner` automatically ensures schema `system` exists before creating `system.migrations`.
  - PostgreSQL `search_path` automatically includes all configured schemas + `public`.
- On **SQLite (`sqlite`)** and **MySQL (`mysql`)**:
  - Automatically resolves to unqualified table names (`products`, `users`, `migrations`) with zero code changes, keeping local SQLite testing effortless.

### Using Schemas in Eloquent Models
Use the `UsesSchema` trait to derive the table name for the configured driver:

```php
<?php

declare(strict_types=1);

namespace App\Modules\Product;

use Illuminate\Database\Eloquent\Model;
use Larapix\Core\Database\SchemaResolver;
use Larapix\Core\Database\UsesSchema;

final class ProductModel extends Model
{
    use UsesSchema;

    protected $table = 'products';

    protected function databaseSchema(): string
    {
        return SchemaResolver::MASTER;
    }
}
```

---

## 4. Worked CRUD Example (Migration → Validation → Persistence → Paginated API)

### Step 1: Create the Migration

```bash
php artisan make:migration create_products_table
```

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Larapix\Core\Database\Migration;
use Larapix\Core\Database\SchemaResolver;

return new class extends Migration {
    public function up(): void
    {
        $this->ensureSchema(SchemaResolver::MASTER);

        $this->schema()->create($this->table(SchemaResolver::MASTER, 'products'), static function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->unsignedInteger('price_cents');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists($this->table(SchemaResolver::MASTER, 'products'));
    }
};
```

### Step 2: Add Validated Input (`FormRequest`)

```bash
php artisan make:request StoreProductRequest --module=Product
```

```php
<?php

declare(strict_types=1);

namespace App\Modules\Product\Http;

use Larapix\Core\Http\FormRequest;

final class StoreProductRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'price_cents' => ['required', 'integer', 'min:0'],
        ];
    }
}
```

### Step 3: Add Concrete Persistence (No Boilerplate Interface Required)

Always call `$this->database->boot()` lazily before querying:

```php
<?php

declare(strict_types=1);

namespace App\Modules\Product;

use Larapix\Core\Database\DatabaseManager;
use Larapix\Core\Database\SchemaResolver;

final class ProductRepository
{
    public function __construct(
        private readonly DatabaseManager $database,
    ) {}

    /**
     * @return array{items: list<array{id: int, name: string, price_cents: int}>, total: int}
     */
    public function paginate(int $limit, int $offset): array
    {
        $this->database->boot();
        $table = $this->database->table(SchemaResolver::MASTER, 'products');
        $conn = $this->database->connection();

        $total = $conn->table($table)->count();
        $rows = $conn->table($table)
            ->select(['id', 'name', 'price_cents'])
            ->orderBy('id')
            ->limit($limit)
            ->offset($offset)
            ->get();

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'price_cents' => (int) $row->price_cents,
            ];
        }

        return ['items' => $items, 'total' => $total];
    }
}
```

### Step 4: Wire Controller & Routes with Standardized Pagination

```php
<?php

declare(strict_types=1);

namespace App\Modules\Product\Http;

use App\Modules\Product\ProductRepository;
use Illuminate\Http\JsonResponse;
use Larapix\Core\Http\ApiResponse;
use Larapix\Core\Http\PageParams;
use Larapix\Core\Http\Request;
use Larapix\Core\Http\RequestContext;

final class ProductController
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly RequestContext $context,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $page = PageParams::fromRequest($request);
        $result = $this->products->paginate($page->perPage, $page->offset());

        return ApiResponse::paginated(
            items: $result['items'],
            total: $result['total'],
            page: $page,
            message: 'Products retrieved successfully',
            requestId: $this->context->requestId(),
        );
    }
}
```

Register routes in `app/Modules/Product/routes.php`:

```php
<?php

declare(strict_types=1);

use App\Modules\Product\Http\ProductController;
use Larapix\Core\Http\Router;

return static function (Router $router): void {
    $router->prefix('api/v1/products')
        ->middleware(['auth'])
        ->name('api.v1.products.')
        ->group(static function (Router $router): void {
            $router->get('/', [ProductController::class, 'index'])->name('index');
        });
};
```

> **When to add a Repository Interface + ServiceProvider?** Introduce an interface (via `php artisan make:repository Product --module=Product`) when a module needs swappable backends, in-memory test doubles without SQLite, or cross-module ports (as `User` does for `Auth`).
