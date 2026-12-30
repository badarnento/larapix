# 4. Autentikasi, Refresh Session, RBAC & Keamanan

> [← Modul & Database](03-modules-and-database.md) · [English](../en/04-authentication-and-security.md) · [Berikutnya: Modul Bawaan & Opsional →](05-built-in-and-optional-modules.md)

Kontrol keamanan diterapkan secara default di seluruh HTTP pipeline, modul `Auth`, dan layanan inti Larapix.

---

## 1. Alur Autentikasi (`app/Modules/Auth/`)

Larapix menggunakan **JWT access token berumur pendek** (`lcobucci/jwt`, default `JWT_TTL=900` detik / 15 menit) yang dipasangkan dengan **sesi database stateful** (`credentials.refresh_sessions`) dan **HttpOnly refresh cookie**.

### Daftar Endpoint

| Method & URI | Middleware | Fungsi |
| --- | --- | --- |
| `POST /api/v1/auth/login` | `CookieIssuanceOriginMiddleware`, `throttle:10,60,email` | Verifikasi email + password, buat sesi (mengeluarkan sesi terlama jika batas `AUTH_MAX_SESSIONS` tercapai), terbitkan JWT + HttpOnly refresh cookie |
| `POST /api/v1/auth/send-otp` | `throttle:10,60,email` | Kirim OTP 6 digit terikat `user_id` (saat `AUTH_OTP_ENABLED=true`) |
| `POST /api/v1/auth/verify-otp` | `CookieIssuanceOriginMiddleware`, `throttle:10,60,email` | Verifikasi OTP 6 digit dan terbitkan JWT + refresh cookie |
| `POST /api/v1/auth/refresh` | `RefreshCookieOriginMiddleware`, `throttle:20,60` | Rotasi refresh in-place CAS atomik + deteksi replay |
| `POST /api/v1/auth/logout` | `RefreshCookieOriginMiddleware`, `throttle:20,60` | Cabut sesi (mendukung Bearer token yang sudah kedaluwarsa dan/atau refresh cookie/body) |
| `POST /api/v1/auth/logout-all` | `auth` | Cabut seluruh sesi aktif milik user saat ini |
| `POST /api/v1/auth/change-password` | `auth`, `throttle:5,60` | Ubah password, cabut semua sesi aktif, dan bersihkan OTP pending |
| `GET /api/v1/auth/me` | `auth` | Profil user terautentikasi (`id`, `email`, `name`, `roles`, `permissions`) |
| `GET /api/v1/auth/roles` | `auth`, `permission:roles.manage` | Daftar role dan permission |
| `PUT /api/v1/auth/users/{id}/roles` | `auth`, `permission:roles.manage` | Ganti role user (dilindungi guard last-admin & pencabutan sesi otomatis) |

### Jaminan Keamanan Sesi Utama
- **Pencabutan Instan**: `AUTH_STATEFUL_ACCESS_TOKEN=true` (wajib di luar `local`/`testing`) memeriksa `(sid, user_id, sha256(access_token))` + `users.is_active` pada setiap request terautentikasi.
- **Deteksi Replay Ketat**: `AUTH_REFRESH_REUSE_GRACE_SECONDS=0` (default & wajib `0` di luar `local`/`testing`). Pemakaian ulang refresh token lama dari riwayat `credentials.refresh_token_history` langsung mencabut seluruh sesi terkait. Klien SPA/mobile harus mengantrekan request refresh secara *single-flight*.
- **Batas Umur Sesi Absolut**: Masa idle (`REFRESH_TOKEN_TTL=1209600`, 14 hari) tidak pernah melampaui umur absolut (`AUTH_REFRESH_MAX_LIFETIME=2592000`, 30 hari; minimal 60 detik divalidasi saat bootstrap).
- **Mode Transport Refresh Token**:
  - **Browser SPA** (`AUTH_REFRESH_TRANSPORT=cookie`, default): atur `CORS_ALLOWED_ORIGINS=https://app.example.com`, `CORS_SUPPORTS_CREDENTIALS=true`, dan `APP_URL=https://api.example.com`. `AUTH_REFRESH_COOKIE_SECURE` dipaksa `true` di luar `local`/`testing`. Guard `Origin`/`Referer` aktif di `/login`, `/verify-otp`, `/refresh`, dan `/logout`.
  - **Klien Native / Mobile**: set `AUTH_REFRESH_TRANSPORT=body` (atau `both` bila melayani web dan mobile bersamaan).
- **OTP & Cloudflare Turnstile (Opsional)**: keduanya OFF secara default (`AUTH_OTP_ENABLED=false`, `AUTH_TURNSTILE_ENABLED=false`). Saat mengaktifkan OTP di produksi, bind implementasi `OtpDeliveryInterface` nyata (`LogOtpDelivery` bawaan menolak jalan di luar `local`/`testing`).

---

## 2. Role-Based Access Control (RBAC)

`php artisan db:seed` hanya mengisi role default (`admin` dan `user` dengan prinsip *least-privilege*) tanpa membuat kredensial admin hardcoded. Buat akun admin secara eksplisit:

```bash
php artisan auth:create-admin --email=admin@example.com --password=ChangeMeNow123!
```

### Melindungi Route

```php
$router->get('/reports', [ReportController::class, 'index'])
    ->middleware(['auth', 'permission:reports.read']);

$router->delete('/reports/{id}', [ReportController::class, 'destroy'])
    ->middleware(['auth', 'role:admin|auditor']);
```

- **Default (fast path)**: role & permission dibaca dari klaim JWT berumur 15 menit.
- **Fresh lookup**: set `AUTH_RBAC_FRESH_LOOKUP=true` jika butuh pemeriksaan permission langsung ke database pada setiap request.
- Perubahan role, pemetaan role-permission, penonaktifan, maupun penghapusan user otomatis mencabut sesi terdampak dan menerapkan lock serialisasi untuk mencegah penghapusan admin terakhir.

---

## 3. Hardening HTTP Bawaan

- **CORS (`config/http.php`)**: fail-closed (allowlist kosong) di luar `local`/`testing`; kombinasi wildcard `*` dengan `CORS_SUPPORTS_CREDENTIALS=true` ditolak.
- **Trusted Proxies (`TRUSTED_PROXIES`)**: diinisialisasi satu kali saat bootstrap; menolak `*`, `REMOTE_ADDR`, dan entri non-IP/CIDR di luar `local`/`testing`. Secara default hanya memercayai `X-Forwarded-For`, `X-Forwarded-Proto`, dan `X-Forwarded-Port`.
- **Rate Limiting (`throttle:<max>,<decay>[,<field>]`)**:
  - `RATE_LIMIT_STORE=cache` (default): single-node atomic `FileStore` lock (menolak `ArrayStore`).
  - `RATE_LIMIT_STORE=redis`: script Lua atomik terdistribusi lintas-replica (butuh `FEATURE_REDIS=true`).
  - `RATE_LIMIT_STORE=memory`: khusus `local`/`testing` (ditolak di staging/production).
  - Fail-closed (`503`) jika penyimpanan rate limiter gagal menulis.
- **API Key (`api.key`)**: membaca header saja (`API_KEY_HEADER=X-API-Key`, tidak pernah query string) dengan perbandingan constant-time `hash_equals()`.
- **Redaksi Log & Exception**: `APP_DEBUG=false` menyembunyikan SQL, stack trace, dan path; `SensitiveDataRedactor` meredaksi secret secara rekursif beserta token `Bearer`.
