# 3. Modules & Multi-Driver Per-Schema Database

> [← Architecture](02-architecture.md) · [Bahasa Indonesia](../id/03-modules-and-database.md) · [Next: Authentication & Security →](04-authentication-and-security.md)

---

## 1. Pragmatic Module Structure

Simple CRUD modules stay flat with just **3 files** by default (`module.php`, `routes.php`, `Http/<Name>Controller.php`). Add requests, services, repositories, models, or a module-owned `database/migrations/` directory only when needed — or pass `--layered` for a full Domain/Application/Infrastructure/Presentation tree.

### Scaffolding a New Module

```bash
# 1. Create minimal 3-file module and auto-register in bootstrap/modules.php
php artisan make:module Product --register

# 2. Add FormRequest validation, business service, repository, and migration
php artisan make:request StoreProductRequest --module=Product
php artisan make:service ProductService --module=Product
php artisan make:repository Product --module=Product
php artisan make:migration create_products_table
```

### Module Manifest (`module.php`)

```php
<?php

declare(strict_types=1);

use App\Modules\Product\ProductServiceProvider;

return [
    'name' => 'product',
    'version' => '1.0.0',
    'enabled' => true,

    // Optional per-module AuditTrails opt-in (defaults to false)
    'allow_audit_trail' => true,
    'audit_events' => ['created', 'updated', 'deleted'],
    'audit_exclude' => ['internal_cost'],

    'dependencies' => ['core', 'database', 'auth'],
    'providers' => [ProductServiceProvider::class],
    'routes' => __DIR__ . '/routes.php',

    // Optional: module-owned migrations (run automatically only while module is enabled)
    'migrations' => __DIR__ . '/database/migrations',
];
```

- **Disabling a module** (`'enabled' => false`) unmounts its providers, routes, and CLI commands without dropping existing database tables or data.
- **Compiled cache**: `php artisan optimize` compiles `config.php`, `modules.php` (including `migrations` and audit settings), and `routes.php` atomically with zero per-request scanning.

---

## 2. Driver-Aware Per-Schema Database

Larapix uses lazy `illuminate/database` (Eloquent ORM + Query Builder + native `Migrator`) with `Larapix\Core\Database\SchemaResolver`.

### Logical Schemas

| Logical Schema | Constant | Purpose | Examples |
| --- | --- | --- | --- |
| **`system`** | `SchemaResolver::SYSTEM` | Framework & shared system tables | `migrations`, `codebook_sets`, `codebook_items`, `system_settings` |
| **`credentials`** | `SchemaResolver::CREDENTIALS` | Authentication, sessions, OTP & RBAC | `users`, `roles`, `permissions`, `role_permissions`, `user_roles`, `refresh_sessions`, `refresh_token_history`, `auth_otps` |
| **`master`** | `SchemaResolver::MASTER` | Core business domain tables | `products`, `customers`, `orders` |

### Portability Across 4 Database Drivers

| Driver | `DB_CONNECTION` | Schema Behavior | Example Table Name |
| --- | --- | --- | --- |
| **PostgreSQL** *(default)* | `pgsql` | Native schemas created automatically (`CREATE SCHEMA IF NOT EXISTS`) | `master.products`, `system.codebook_sets` |
| **SQL Server** | `sqlsrv` | Native T-SQL schemas created automatically (`CREATE SCHEMA [name]`) | `master.products`, `system.codebook_sets` |
| **MySQL / MariaDB** | `mysql` | Transparent unqualified portable table names | `products`, `codebook_sets` |
| **SQLite** | `sqlite` | Transparent unqualified portable table names | `products`, `codebook_sets` |

Set `DB_SCHEMAS_ENABLED=false` in `.env` if you want unqualified table names even on PostgreSQL/SQL Server.

---

## 3. Writing Portable Migrations & Eloquent Models

### Portable Migration (`Larapix\Core\Database\Migration`)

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
            $table->string('sku', 64)->unique();
            $table->string('name', 150);
            $table->unsignedInteger('price_cents');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Only drop tables owned by this migration — never DROP SCHEMA CASCADE
        $this->schema()->dropIfExists($this->table(SchemaResolver::MASTER, 'products'));
    }
};
```

### Portable Eloquent Model

```php
<?php

declare(strict_types=1);

namespace App\Modules\Product;

use Illuminate\Database\Eloquent\Model;
use Larapix\Core\Database\SchemaResolver;

final class ProductModel extends Model
{
    protected $table = 'products';
    protected $fillable = ['sku', 'name', 'price_cents'];

    public function getTable(): string
    {
        return SchemaResolver::qualifyFromConfig($this->getConnection(), SchemaResolver::MASTER, 'products');
    }
}
```

### Transactions & `afterCommit`

Always wrap multi-step writes (and all writes on AuditTrails-enabled modules) inside `$database->transaction(...)`. Schedule post-commit side effects (such as cache invalidation or external notifications) using `$database->afterCommit(...)` so callbacks are discarded automatically if the outermost transaction rolls back:

```php
return $this->database->transaction(function () use ($input): ProductRecord {
    $record = $this->repository->create($input);
    $this->database->afterCommit(fn() => $this->cache->invalidateAll());

    return $record;
});
```

---

## 4. Pagination & Validation

- **`FormRequest`**: extend `Larapix\Core\Http\FormRequest` and define `rules(): array`. Mutation requests read strictly from the request body (not query params), reject malformed JSON with `400`, and render validation failures as `422` `ApiResponse` envelopes.
- **`PageParams`**: use `PageParams::fromRequest($request)` to enforce safe bounds (`PAGINATION_MAX_PER_PAGE=100`, `PAGINATION_MAX_OFFSET=100000`) before calculating SQL offsets.
