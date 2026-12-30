# 5. Modul Bawaan & Opsional: AuditTrails, Codebook & SystemSettings

> [← Autentikasi & Keamanan](04-authentication-and-security.md) · [English](../en/05-built-in-and-optional-modules.md) · [Berikutnya: Extension, CLI & QA →](06-extensions-and-cli.md)

---

## 1. AuditTrails (`app/Modules/AuditTrails/`) — Aktif, Opt-In Per Modul

Larapix menyediakan modul audit logging otomatis dan **asinkron** menggunakan **Transactional Outbox Pattern**.

- **Opt-in per modul**: `allow_audit_trail` bernilai `false` secara default — modul yang tidak mengaktifkannya tidak terkena overhead penulisan sama sekali.
- **Tanpa boilerplate pada model**: tidak perlu trait, observer, atau pemanggilan log manual di setiap model Eloquent biasa.
- **Atomisitas transaksi ketat**: `AUDIT_REQUIRE_TRANSACTION=true` (default) memverifikasi melalui priority-prepended wildcard listener (`EventDispatcher::prependWildcard()`) bahwa mutasi Eloquent pada modul teraudit berjalan di dalam `$database->transaction(...)` *sebelum* SQL bisnis dieksekusi.
- **Penyaringan data sensitif**: menyaring `audit_exclude` modul, daftar secret global, `hash` / `*_hash`, key sensitif bersarang pada kolom ber-cast JSON (sambil tetap mempertahankan diff teks biasa `"{}"` vs `"[]"`), token `Bearer` di atribut maupun metadata HTTP (`user_agent`, `ip_address`, `request_id`), serta menolak primary key sensitif kecuali model menyediakan `auditEntityId(): string` yang aman.

### Mengaktifkan Audit pada Sebuah Modul

Tambahkan pada `module.php` modul yang bersangkutan:

```php
return [
    'name' => 'orders',
    'enabled' => true,
    'allow_audit_trail' => true,
    'audit_events' => ['created', 'updated', 'deleted', 'restored'],
    'audit_exclude' => ['card_token', 'internal_pin'],
    // ...
];
```

### Worker & Perintah Operasional CLI

```bash
php artisan audit:work [--once] [--batch=<N>] [--sleep=2] [--connection=]
php artisan audit:failed [--limit=50] [--connection=]
php artisan audit:retry [--id=<ID> | --all] [--connection=]
php artisan audit:prune [--days=90] [--outbox-days=7] [--connection=]
```

- Pengambilan batch multi-worker memakai `FOR UPDATE SKIP LOCKED` (`pgsql`/`mysql`/`mariadb`) + **fencing token** unik per claim (`<worker>:<uuidv7>`), mencegah worker lambat yang kehilangan lease menimpa baris yang sudah diproses worker lain.
- Pengiriman ke `audit_trails` memakai `INSERT` normal dalam savepoint (bukan `INSERT IGNORE`), sehingga hanya konflik `event_id` duplikat yang dianggap idempoten, sementara error SQL asli masuk antrean retry backoff eksponensial hingga dead-letter (`failed`).
- API read-only (dilindungi `auth` + `permission:audit_trails.read`):
  - `GET /api/v1/audit-trails` (`?module=`, `?entity_type=`, `?entity_id=`, `?event=`, `?actor_id=`, `?request_id=`, `?from=`, `?to=`)
  - `GET /api/v1/audit-trails/{id}`

---

## 2. Codebook (`app/Modules/Codebook/`) — Nonaktif Default

Manajemen data referensi dan lookup bersama (mis. `order_status`, `payment_method`, `country`) di schema **`system`** (`system.codebook_sets`, `system.codebook_items` di PostgreSQL/SQL Server; tanpa prefix di MySQL/SQLite).

> Simpan entitas master domain yang kompleks (pelanggan, produk, faktur) di modul domain terpisah — gunakan `Codebook` khusus untuk daftar lookup datar.

### Aktivasi & Migrasi

```dotenv
MODULE_CODEBOOK_ENABLED=true
```
```bash
php artisan migrate && php artisan db:seed
```

### API & CLI

| Method | Endpoint | Permission | Fungsi |
| --- | --- | --- | --- |
| `GET` | `/api/v1/codebook/sets` | `codebook.read` | Daftar set berpaginasi (`?is_active=`, `?search=`) |
| `GET` | `/api/v1/codebook/sets/{code}` | `codebook.read` | Detail set + item (`?include_inactive=true`) |
| `GET` | `/api/v1/codebook/sets/{code}/items` | `codebook.read` | Lookup item ter-cache terurut `sort_order, code` |
| `GET` | `/api/v1/codebook/sets/{code}/items/{itemCode}` | `codebook.read` | Lookup satu item |
| `POST/PUT/DELETE` | `/api/v1/codebook/sets[/{code}]` | `codebook.manage` | Kelola set (hapus dengan row lock parent) |
| `POST/PUT/DELETE` | `/api/v1/codebook/sets/{code}/items[/{itemCode}]` | `codebook.manage` | Kelola item (unik per `(set_id, code)`) |

- **Cache aman lintas-worker**: `CodebookCache` memakai increment generasi Lua atomik di Redis (saat `FEATURE_REDIS=true`) atau `LockProvider` atomik di `FileStore` dengan namespace `CACHE_PREFIX`, melewati cache di dalam transaksi aktif, dan menginvalidasi lewat `afterCommit()`.
- **CLI**: `php artisan codebook:cache-clear [--set=<code>]`.
- Otomatis teraudit oleh `AuditTrails` (`allow_audit_trail => true`).

---

## 3. SystemSettings (`app/Modules/SystemSettings/`) — Nonaktif Default

Pengaturan aplikasi/bisnis dinamis di tabel **`system.system_settings`** dengan validasi tipe ketat, visibilitas public/private, enkripsi AES-256 opsional, pelacakan `updated_by` & `revision` atomik, serta invalidasi cache lintas-worker.

### Aktivasi & Migrasi

```dotenv
MODULE_SYSTEM_SETTINGS_ENABLED=true
```
```bash
php artisan migrate && php artisan db:seed
```

### Aturan Keamanan & Validasi Tipe
- **Blocklist rahasia bootstrap**: menolak penyimpanan rahasia infrastruktur (`APP_KEY`, `JWT_SECRET`, `DB_PASSWORD`, `REDIS_PASSWORD`, `API_KEYS`, `TURNSTILE_SECRET`, cloud secret, dll. — termasuk variasi camelCase & separator) dengan `422`.
- **Validasi tipe ketat (`value_type`)**:
  - `string` (boleh `null`), `integer` (non-null 64-bit signed), `float` (non-null lossless IEEE-754), `boolean` (non-null), `json` (non-null objek `{}` / array `[]`).
- **Setting terenkripsi**:
  - Tidak boleh ditandai `is_public = true` (`422`).
  - Mengabaikan `is_encrypted` (HTTP) atau `--encrypt` (CLI) saat update **mempertahankan** mode enkripsi yang ada. Menurunkan ke plaintext wajib konfirmasi eksplisit (`allow_encryption_downgrade: true` atau `--allow-plaintext-downgrade`).
  - Disimpan khusus di `encrypted_value` (`value = NULL`), hanya di-cache dalam bentuk ciphertext, disamarkan sebagai `"[ENCRYPTED]"` pada respons API admin dan `settings:get` default, serta dikecualikan dari `AuditTrails` (`audit_exclude => ['encrypted_value']`) sementara `revision` naik atomik dengan row lock (`FOR UPDATE`).
- **Endpoint publik**: `GET /api/v1/settings/public` (`throttle:60,60`) membaca langsung dari database (`is_public = true AND is_encrypted = false`) sehingga pencabutan `is_public` langsung berlaku tanpa jeda cache.

### API & CLI

| Method | Endpoint | Akses | Fungsi |
| --- | --- | --- | --- |
| `GET` | `/api/v1/settings/public` | Publik (`throttle:60,60`) | Hanya setting publik yang tidak terenkripsi |
| `GET` | `/api/v1/settings` | `auth` + `settings.read` | Daftar admin berpaginasi (`?group=`, `?is_public=`) |
| `GET` | `/api/v1/settings/{group}/{key}` | `auth` + `settings.read` | Detail setting (nilai terenkripsi disamarkan) |
| `PUT/DELETE` | `/api/v1/settings/{group}/{key}` | `auth` + `settings.manage` | Simpan / hapus setting (teraudit + invalidasi cache pasca-commit) |

```bash
php artisan settings:set app banner "Halo" --type=string --public
php artisan settings:set billing webhook_secret "whsec_123" --encrypt
php artisan settings:get billing webhook_secret [--decrypt]
php artisan settings:cache-clear [--group=<g> --key=<k>]
```

Menonaktifkan kembali `Codebook` atau `SystemSettings` tidak menghapus tabel maupun data yang sudah tersimpan.
