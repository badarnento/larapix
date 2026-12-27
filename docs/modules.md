# Application Modules & Database Architecture

Larapi modules follow a clean, flat Laravel-inspired structure: start with **3 files**, and add `FormRequest`, persistence, or services only when a feature needs them.

---

## 1. Built-In Starter Modules

Larapi ships with **3 core API starter modules** registered in [bootstrap/modules.php](../bootstrap/modules.php):

| Module | Directory | Responsibility |
| --- | --- | --- |
| **`Health`** | `app/Modules/Health/` | 3-file liveness (`GET /api/v1/health`, DB-free) and readiness (`GET /api/v1/health/ready`, optional `HEALTH_CHECK_DB=true` `SELECT 1` probe). |
| **`Auth`** | `app/Modules/Auth/` | Stateless JWT access tokens (`15m`), opaque SHA-256 refresh tokens with atomic rotation & family reuse detection, RBAC (`roles`, `permissions`, `role:`, `permission:`), `change-password`, `logout`, `logout-all`, and `auth:prune-tokens`. |
| **`User`** | `app/Modules/User/` | Paginated User CRUD protected by RBAC (`users.read`, `users.write`, `users.delete`), single-lookup race-safe `update()`, default least-privilege `user` role assignment, and `UserCredentialsProviderInterface` implementation for `Auth`. |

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

`dependencies` accepts core capabilities (`core`, `http`, `database`, `cache`, `logging`), other module names, or enabled extension names (`queue`, `redis`, `filesystem`, `scheduler`). Circular, missing, or disabled dependencies fail fast at Stage 8 (`DependencyValidation`).

---

## 3. Driver-Aware Per-Schema Database Architecture

Larapi defaults to **PostgreSQL (`pgsql`)** with logical schema isolation managed by `Larapi\Core\Database\SchemaResolver`:

| Logical Schema | Default Physical Schema | Purpose |
| --- | --- | --- |
| `SchemaResolver::SYSTEM` | `system` | Infrastructure metadata (`system.migrations`) |
| `SchemaResolver::CREDENTIALS` | `credentials` | Identity, RBAC & sessions (`users`, `roles`, `permissions`, `role_permissions`, `user_roles`, `refresh_sessions`, `auth_otps`) |
| `SchemaResolver::MASTER` | `master` | Business & master data tables for your application modules |

### Multi-Driver Portability
- On **PostgreSQL (`pgsql`)** and **SQL Server (`sqlsrv`)** (when `DB_SCHEMAS_ENABLED=true`):
  - `$database->table(SchemaResolver::MASTER, 'products')` resolves to `master.products`.
  - `MigrationRunner` automatically ensures schema `system` exists before creating `system.migrations`.
  - PostgreSQL `search_path` automatically includes all configured schemas + `public`.
- On **SQLite (`sqlite`)** and **MySQL (`mysql`)**:
  - Automatically resolves to unqualified table names (`products`, `users`, `migrations`) with zero code changes, keeping local SQLite testing effortless.

### Using Schemas in Eloquent Models
Use the `UsesSchema` trait so the same Model works identically across PostgreSQL, SQL Server, SQLite, and MySQL:

```php
<?php

declare(strict_types=1);

namespace App\Modules\Product;

use Illuminate\Database\Eloquent\Model;
use Larapi\Core\Database\SchemaResolver;
use Larapi\Core\Database\UsesSchema;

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
use Larapi\Core\Database\Migration;
use Larapi\Core\Database\SchemaResolver;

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

use Larapi\Core\Http\FormRequest;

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

use Larapi\Core\Database\DatabaseManager;
use Larapi\Core\Database\SchemaResolver;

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
use Larapi\Core\Http\ApiResponse;
use Larapi\Core\Http\PageParams;
use Larapi\Core\Http\Request;
use Larapi\Core\Http\RequestContext;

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
use Larapi\Core\Http\Router;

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
