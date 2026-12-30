# 4. Authentication, Refresh Sessions, RBAC & Security

> [← Modules & Database](03-modules-and-database.md) · [Bahasa Indonesia](../id/04-authentication-and-security.md) · [Next: Built-In & Optional Modules →](05-built-in-and-optional-modules.md)

Security controls are enforced by default across Larapix's HTTP pipeline, `Auth` module, and core services.

---

## 1. Authentication Flow (`app/Modules/Auth/`)

Larapix uses **short-lived JWT access tokens** (`lcobucci/jwt`, default `JWT_TTL=900` seconds / 15 min) paired with **stateful database refresh sessions** (`credentials.refresh_sessions`) and **HttpOnly refresh cookies**.

### Endpoints

| Method & URI | Middleware | Purpose |
| --- | --- | --- |
| `POST /api/v1/auth/login` | `CookieIssuanceOriginMiddleware`, `throttle:10,60,email` | Authenticate email + password, create session (evicting oldest if `AUTH_MAX_SESSIONS` reached), issue JWT + HttpOnly refresh cookie |
| `POST /api/v1/auth/send-otp` | `throttle:10,60,email` | Issue 6-digit `user_id`-bound login OTP (when `AUTH_OTP_ENABLED=true`) |
| `POST /api/v1/auth/verify-otp` | `CookieIssuanceOriginMiddleware`, `throttle:10,60,email` | Verify 6-digit OTP and issue JWT + refresh cookie |
| `POST /api/v1/auth/refresh` | `RefreshCookieOriginMiddleware`, `throttle:20,60` | Atomic in-place CAS refresh rotation + replay detection |
| `POST /api/v1/auth/logout` | `RefreshCookieOriginMiddleware`, `throttle:20,60` | Revoke session (accepts expired `Authorization: Bearer` token and/or refresh cookie/body) |
| `POST /api/v1/auth/logout-all` | `auth` | Revoke all active sessions for the current user |
| `POST /api/v1/auth/change-password` | `auth`, `throttle:5,60` | Update password, revoke all active sessions, and purge pending OTPs |
| `GET /api/v1/auth/me` | `auth` | Return current authenticated user (`id`, `email`, `name`, `roles`, `permissions`) |
| `GET /api/v1/auth/roles` | `auth`, `permission:roles.manage` | List roles and permissions |
| `PUT /api/v1/auth/users/{id}/roles` | `auth`, `permission:roles.manage` | Replace a user's roles (with last-admin lockout protection & session revocation) |

### Key Session Security Invariants
- **Instant Revocation**: `AUTH_STATEFUL_ACCESS_TOKEN=true` (enforced outside `local`/`testing`) verifies `(sid, user_id, sha256(access_token))` + `users.is_active` on every authenticated request.
- **Strict Replay Detection**: `AUTH_REFRESH_REUSE_GRACE_SECONDS=0` (default & enforced outside `local`/`testing`). Replaying any consumed refresh token across the session's `credentials.refresh_token_history` immediately revokes the entire session. SPAs/mobile apps should serialize concurrent refreshes client-side (single-flight).
- **Bounded Session Lifetime**: Idle expiry (`REFRESH_TOKEN_TTL=1209600`, 14d) never extends past `AUTH_REFRESH_MAX_LIFETIME=2592000` (30d, minimum 60s validated at bootstrap).
- **Transport Modes**:
  - **Browser SPAs** (`AUTH_REFRESH_TRANSPORT=cookie`, default): set `CORS_ALLOWED_ORIGINS=https://app.example.com`, `CORS_SUPPORTS_CREDENTIALS=true`, and `APP_URL=https://api.example.com`. `AUTH_REFRESH_COOKIE_SECURE` is forced `true` outside `local`/`testing`. Origin/Referer checks run on `/login`, `/verify-otp`, `/refresh`, and `/logout`.
  - **Native / Mobile Clients**: set `AUTH_REFRESH_TRANSPORT=body` (or `both` to support web + mobile simultaneously).
- **Opt-In OTP & Cloudflare Turnstile**: Both are OFF by default (`AUTH_OTP_ENABLED=false`, `AUTH_TURNSTILE_ENABLED=false`). When enabling OTP in production, bind a real `OtpDeliveryInterface` implementation (the default `LogOtpDelivery` fails closed outside `local`/`testing`).

---

## 2. Role-Based Access Control (RBAC)

`php artisan db:seed` seeds two idempotent default roles (`admin` and least-privilege `user`) with zero hardcoded admin accounts. Provision administrators explicitly:

```bash
php artisan auth:create-admin --email=admin@example.com --password=ChangeMeNow123!
```

### Protecting Routes

```php
$router->get('/reports', [ReportController::class, 'index'])
    ->middleware(['auth', 'permission:reports.read']);

$router->delete('/reports/{id}', [ReportController::class, 'destroy'])
    ->middleware(['auth', 'role:admin|auditor']);
```

- **Default (fast path)**: roles & permissions are read from the short-lived 15-minute JWT.
- **Immediate DB lookup**: set `AUTH_RBAC_FRESH_LOOKUP=true` to query RBAC tables on every request.
- Changing roles, role-permission mappings, deactivating, or deleting a user atomically revokes affected sessions and enforces serialized last-admin protection.

---

## 3. HTTP Hardening Controls

- **CORS (`config/http.php`)**: Fail-closed empty allowlist outside `local`/`testing`; wildcard `*` paired with `CORS_SUPPORTS_CREDENTIALS=true` is rejected.
- **Trusted Proxies (`TRUSTED_PROXIES`)**: Configured once at bootstrap; rejects `*`, `REMOTE_ADDR`, and non-IP/CIDR entries outside `local`/`testing`. Defaults strictly to `X-Forwarded-For`, `X-Forwarded-Proto`, and `X-Forwarded-Port`.
- **Rate Limiting (`throttle:<max>,<decay>[,<field>]`)**:
  - `RATE_LIMIT_STORE=cache` (default): single-node atomic `FileStore` lock (refuses `ArrayStore`).
  - `RATE_LIMIT_STORE=redis`: distributed atomic Lua script across replicas (requires `FEATURE_REDIS=true`).
  - `RATE_LIMIT_STORE=memory`: local/testing only (rejected in staging/production).
  - Fails closed (`503`) on backend write failures.
- **API Key Auth (`api.key`)**: Reads header (`API_KEY_HEADER=X-API-Key`) strictly (never query string) with constant-time `hash_equals()`.
- **Log & Exception Redaction**: `APP_DEBUG=false` hides SQL, stack traces, and paths; `SensitiveDataRedactor` recursively redacts secrets and inline `Bearer` tokens.
