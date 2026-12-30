# 3. Modul & Database Per-Schema Lintas-Driver

> [← Arsitektur](02-architecture.md) · [English](../en/03-modules-and-database.md) · [Berikutnya: Autentikasi & Keamanan →](04-authentication-and-security.md)

---

## 1. Struktur Modul Pragmatis

Modul CRUD sederhana cukup memakai **3 file** secara default (`module.php`, `routes.php`, `Http/<Name>Controller.php`). Tambahkan `FormRequest`, service, repository, model, atau folder migrasi milik modul (`database/migrations/`) hanya saat fitur membutuhkannya — atau gunakan `--layered` untuk struktur Domain/Application/Infrastructure/Presentation lengkap.

### Membuat Modul Baru

```bash
# 1. Buat modul minimal 3 file dan daftarkan otomatis di bootstrap/modules.php
php artisan make:module Product --register

# 2. Tambahkan FormRequest, service, repository, dan migrasi sesuai kebutuhan
php artisan make:request StoreProductRequest --module=Product
php artisan make:service ProductService --module=Product
php artisan make:repository Product --module=Product
php artisan make:migration create_products_table
```

### Manifest Modul (`module.php`)

```php
<?php

declare(strict_types=1);

use App\Modules\Product\ProductServiceProvider;

return [
    'name' => 'product',
    'version' => '1.0.0',
    'enabled' => true,

    // Opsional: aktifkan AuditTrails per modul (default false)
    'allow_audit_trail' => true,
    'audit_events' => ['created', 'updated', 'deleted'],
    'audit_exclude' => ['internal_cost'],

    'dependencies' => ['core', 'database', 'auth'],
    'providers' => [ProductServiceProvider::class],
    'routes' => __DIR__ . '/routes.php',

    // Opsional: migrasi milik modul (otomatis dijalankan hanya saat modul aktif)
    'migrations' => __DIR__ . '/database/migrations',
];
```

- **Menonaktifkan modul** (`'enabled' => false`) melepas provider, route, dan command CLI-nya tanpa pernah menghapus tabel atau data yang sudah ada di database.
- **Cache produksi**: `php artisan optimize` mengompilasi `config.php`, `modules.php` (termasuk `migrations` dan kebijakan audit), serta `routes.php` secara atomik tanpa scanning filesystem per request.

---

## 2. Database Per-Schema Lintas-Driver

Larapix menggunakan `illuminate/database` secara lazy (Eloquent ORM + Query Builder + `Migrator` native) dengan `Larapix\Core\Database\SchemaResolver`.

### Pembagian Schema Logis

| Schema Logis | Konstanta | Fungsi | Contoh Tabel |
| --- | --- | --- | --- |
| **`system`** | `SchemaResolver::SYSTEM` | Tabel sistem & referensi bersama | `migrations`, `codebook_sets`, `codebook_items`, `system_settings` |
| **`credentials`** | `SchemaResolver::CREDENTIALS` | Autentikasi, sesi, OTP & RBAC | `users`, `roles`, `permissions`, `role_permissions`, `user_roles`, `refresh_sessions`, `refresh_token_history`, `auth_otps` |
| **`master`** | `SchemaResolver::MASTER` | Tabel domain bisnis utama | `products`, `customers`, `orders` |

### Portabilitas di 4 Driver Database

| Driver | `DB_CONNECTION` | Perilaku Schema | Contoh Nama Tabel |
| --- | --- | --- | --- |
| **PostgreSQL** *(default)* | `pgsql` | Schema native dibuat otomatis (`CREATE SCHEMA IF NOT EXISTS`) | `master.products`, `system.codebook_sets` |
| **SQL Server** | `sqlsrv` | Schema T-SQL native dibuat otomatis (`CREATE SCHEMA [name]`) | `master.products`, `system.codebook_sets` |
| **MySQL / MariaDB** | `mysql` | Fallback transparan ke nama tabel portabel tanpa prefix schema | `products`, `codebook_sets` |
| **SQLite** | `sqlite` | Fallback transparan ke nama tabel portabel tanpa prefix schema | `products`, `codebook_sets` |

Set `DB_SCHEMAS_ENABLED=false` di `.env` bila kamu ingin menonaktifkan pemisahan schema sekalipun memakai PostgreSQL/SQL Server.

---

## 3. Menulis Migrasi & Model Eloquent Portabel

### Migrasi Portabel (`Larapix\Core\Database\Migration`)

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
        // Hanya hapus tabel milik migrasi ini — jangan pernah DROP SCHEMA CASCADE
        $this->schema()->dropIfExists($this->table(SchemaResolver::MASTER, 'products'));
    }
};
```

### Model Eloquent Portabel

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

### Transaksi & `afterCommit`

Selalu bungkus mutasi multi-langkah (dan semua mutasi pada modul yang mengaktifkan `AuditTrails`) di dalam `$database->transaction(...)`. Jadwalkan side-effect setelah commit (seperti invalidasi cache) memakai `$database->afterCommit(...)` agar otomatis dibatalkan jika transaksi terluar mengalami rollback:

```php
return $this->database->transaction(function () use ($input): ProductRecord {
    $record = $this->repository->create($input);
    $this->database->afterCommit(fn() => $this->cache->invalidateAll());

    return $record;
});
```

---

## 4. Paginasi & Validasi

- **`FormRequest`**: turunkan dari `Larapix\Core\Http\FormRequest` dan definisikan `rules(): array`. Request mutasi hanya membaca dari body (bukan query string), menolak JSON rusak dengan `400`, dan mengembalikan error validasi `422` dalam format `ApiResponse`.
- **`PageParams`**: gunakan `PageParams::fromRequest($request)` untuk membatasi paginasi secara aman (`PAGINATION_MAX_PER_PAGE=100`, `PAGINATION_MAX_OFFSET=100000`) sebelum menghitung offset SQL.
