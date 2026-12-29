# Security Architecture

Security controls are built directly into Larapix's HTTP pipeline, `Auth` module, and core services rather than bolted on after the fact.

---

## 1. Default Security Posture

| Control | Default | Implementation |
| --- | --- | --- |
| **Exception Sanitization** | **ON** | `ExceptionRenderer` hides SQL, stack traces, secrets, and file paths whenever `APP_DEBUG=false`. |
| **Request Correlation ID** | **ON** | `HttpKernel::handle()` validates incoming UUIDs once per request (blocking header/log forging) or generates RFC 9562 UUIDv7, propagating `X-Request-Id` on every request/response header and Monolog log record, plus `meta.request_id` on error JSON responses. |
| **Security Headers** | **ON** | `SecurityHeadersMiddleware` sets `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy`; `ResponseEmitter` strips `X-Powered-By`. |
| **Trusted Proxies** | **Fail-Closed (Bootstrap-Once)** | `TrustedProxiesMiddleware::configureFromConfig()` initializes Symfony trusted proxies once during HTTP bootstrap, defaults strictly to `X-Forwarded-For`, `X-Forwarded-Proto`, and `X-Forwarded-Port` (never `Host`/`Prefix` unless explicitly opted in via `TRUSTED_PROXY_HEADERS`), and rejects wildcard `*`, `REMOTE_ADDR`, and any non-IP/CIDR sentinel outside `local`/`testing`. |
| **CORS** | **Fail-Closed Outside `local`/`testing`** | `CorsMiddleware` handles empty `204` preflight, exposes `X-Request-Id`, preserves CORS headers on `4xx`/`5xx` errors, defaults `CORS_ALLOWED_ORIGINS` to `''` outside `local`/`testing`, and fails closed if `*` is paired with `CORS_SUPPORTS_CREDENTIALS=true`. |
| **Rate Limiting** | **Opt-In Route (`throttle`)** | `RateLimitMiddleware` keys on canonical route identity + HTTP method (plus optional normalized hashed account identifier via `throttle:10,60,email`) and fails closed (`503`) if the backend errors. Backends: single-node atomic `FileStore` lock (`RATE_LIMIT_STORE=cache`, default; refuses process-local `ArrayStore` and non-`LockProvider` stores at boot and runtime), distributed atomic Lua `RedisRateLimiterStore` (`RATE_LIMIT_STORE=redis` + `FEATURE_REDIS=true`), or dev/test-only bounded non-evicting `InMemoryRateLimiterStore` (`memory`, rejected outside `local`/`testing`). |
| **API Key Auth** | **Opt-In Route (`api.key`)** | `ApiKeyMiddleware` reads headers **only** (never query strings) and compares keys using constant-time `hash_equals()`. |
| **Session-Bound JWT Auth** | **Opt-In Route (`auth`)** | `LcobucciJwtTokenService` + `JwtAuthGuard` enforce RFC 7518 HMAC key minimums (`HS256` ≥ 32B, `HS384` ≥ 48B, `HS512` ≥ 64B) at bootstrap, require `exp`, `iat` (`exp > iat`), exact `iss === JWT_ISSUER`, optional `JWT_AUDIENCE` (`aud`), and require `AUTH_STATEFUL_ACCESS_TOKEN=true` outside `local`/`testing` for immediate DB-backed session revocation. |
| **Refresh Sessions & Token History** | **ON (`Auth` module)** | One row per device session in `credentials.refresh_sessions` (`session_id` UUIDv7, `generation`, `token_hash`, `previous_token_hash`, `rotated_at`, `access_token_hash`, `expires_at`, `absolute_expires_at`, truncated `user_agent` ≤ 512 chars) plus `credentials.refresh_token_history` for full-family multi-rotation replay detection. Strictly enforces `min(idle, absolute)` expiry (14d idle + 30d absolute; minimum 60s validated at bootstrap with no silent inflation and no unlimited sessions outside `local`/`testing`), strict `0s` replay revocation (`AUTH_REFRESH_REUSE_GRACE_SECONDS=0`, enforced `0` outside `local`/`testing`), atomic row-locked `AUTH_MAX_SESSIONS=2`, HttpOnly cookie transport + Origin guard, and `auth:prune-tokens`. |
| **2-Step Login OTP & Turnstile** | **OFF by default** | Configurable via `AUTH_OTP_ENABLED=false` (PostgreSQL `pg_advisory_xact_lock` + atomic conditional cooldown upsert/insert + `user_id` ownership binding + email-change OTP invalidation + atomic attempt-count/consume on `credentials.auth_otps`, dummy hash verification, `LogOtpDelivery` fail-closed outside `local`/`testing`, pruned by `auth:prune-tokens`) and `AUTH_TURNSTILE_ENABLED=false` (`CloudflareTurnstileVerifier` on `/login`, `/send-otp`, `/verify-otp`). |
| **RBAC Authorization** | **Opt-In Route (`role`, `permission`)** | Normalized `credentials.{roles, permissions, role_permissions, user_roles}` tables; default `user` role has zero global directory permissions (`GET /api/v1/auth/me` for self-service); `POST /api/v1/users` requires `auth` + `permission:users.write`; role assignments, role-permission changes, deactivation, deletion, and password changes atomically revoke affected sessions + pending OTPs; serialized privilege-mutation locks (`pgsql` `pg_advisory_xact_lock`, `mysql`/`mariadb` `FOR UPDATE` on `permissions.slug = 'roles.manage'`, `sqlite` immediate write-lock promotion for single-node local use only; unsupported drivers fail closed) prevent self-lockout and concurrent mutual last-admin removal. |
| **Log & Cache Redaction** | **ON** | `SensitiveDataRedactor` recursively redacts sensitive keys (`password`, `password_hash`, `otp_code`, `turnstile_token`, `cookie`, `jwt_secret`, `token`, `authorization`, `x-api-key`, etc.) and inline `Bearer` tokens; `FileStore` sets `serializableClasses: false`; `OptimizeCommand` & `EnvFileWriter` write secrets with `0600` permissions. |
| **Encryption & Hashing** | **Fail-Closed** | `BcryptPasswordHasher` (`BCRYPT_ROUNDS=12`, strict 72-byte password cap with no silent truncation, cost-matched dummy login verification) and `AesEncrypterAdapter` (strict 32-byte `APP_KEY`). |

---

## 2. Authentication, Refresh Sessions, OTP & Turnstile

### Endpoints

| Method & URI | Middleware | Behavior |
| --- | --- | --- |
| `POST /api/v1/auth/login` | `CookieIssuanceOriginMiddleware`, `throttle:10,60,email` | Validates trusted `Origin`/`Referer` when issuing cookies (blocking cross-site login CSRF while preserving native `body` transport), verifies Turnstile (if enabled) and email + password + `is_active` with cost-matched dummy bcrypt and uniform generic `401` errors. Re-verifies credentials and reads fresh RBAC claims inside the locked per-user session transaction before enforcing `AUTH_MAX_SESSIONS` and 14d idle + 30d absolute expiry. |
| `POST /api/v1/auth/send-otp` | `throttle:10,60,email` | Atomically enforces resend cooldown and upserts a `user_id`-bound 6-digit login OTP (requires `AUTH_OTP_ENABLED=true`, valid password, and Turnstile when enabled). |
| `POST /api/v1/auth/verify-otp` | `CookieIssuanceOriginMiddleware`, `throttle:10,60,email` | Validates trusted `Origin`/`Referer` when issuing cookies, verifies Turnstile (if enabled), performs constant-cost dummy verification on missing records, atomically increments attempts and consumes the `user_id`-bound 6-digit OTP (preventing cross-account reuse after email changes), creates session, and sets HttpOnly cookie. |
| `POST /api/v1/auth/refresh` | `RefreshCookieOriginMiddleware`, `throttle:20,60` | Validates trusted `Origin`/`Referer` when a refresh cookie is presented, performs atomic in-place CAS rotation + `credentials.refresh_token_history` archival without extending `absolute_expires_at`, detects multi-rotation replay across the entire session family, and rotates cookie. |
| `POST /api/v1/auth/logout` | `RefreshCookieOriginMiddleware`, `throttle:20,60` | Works even when the access token has expired (no `auth` middleware): validates trusted `Origin`/`Referer` when a refresh cookie is presented, revokes the session via expired `Authorization: Bearer` and/or refresh cookie/body, clears the HttpOnly cookie only when presented, and returns `200`. |
| `POST /api/v1/auth/logout-all` | `auth` | Revokes all active sessions for the authenticated user and clears the HttpOnly cookie. |
| `POST /api/v1/auth/change-password` | `auth`, `throttle:5,60` | Verifies `current_password`, enforces `different:current_password` and ≤ 72 bytes, atomically updates password hash, revokes all active sessions, purges pending `auth_otps`, and clears the HttpOnly cookie. |
| `GET /api/v1/auth/me` | `auth` | Returns authenticated `id`, `email`, `name`, `roles`, and `permissions`. |
| `GET /api/v1/auth/roles` | `auth`, `permission:roles.manage` | Lists configured roles and their permission slugs. |
| `PUT /api/v1/auth/users/{id}/roles` | `auth`, `permission:roles.manage` | Replaces a user's roles (validates user and role slugs exist). |

### Refresh Rotation, Session Limit & Reuse Grace Window
1. Each login creates **one row** in `credentials.refresh_sessions` with a UUIDv7 `session_id`, `token_hash`, and `access_token_hash`. If active sessions reach `AUTH_MAX_SESSIONS` (default `2`), the oldest active session is evicted first.
2. When `AUTH_STATEFUL_ACCESS_TOKEN=true` (default), `JwtAuthGuard` verifies the JWT signature/claims and confirms the exact `(sid, user_id, sha256(access_token))` row is unrevoked, unexpired, and owned by an active user (`is_active = true`). Database errors propagate as `5xx` (never `401`) so transient DB blips do not force-logout active clients.
3. Refreshing performs an atomic **in-place Compare-and-Swap `UPDATE`**: moving the old `token_hash` into `previous_token_hash` (and archiving it in `credentials.refresh_token_history`), recording `rotated_at = NOW()`, and installing the new `token_hash` and `access_token_hash` (immediately invalidating the previous access token) without extending `absolute_expires_at` (`effectiveExpiresAt = min(now + idleTtl, absoluteExpiresAt)`). `AUTH_REFRESH_MAX_LIFETIME` is validated at bootstrap (`≥ 60` seconds; never silently inflated at runtime).
4. If a consumed refresh token is replayed:
   - **Strict RFC 9700 mode (`AUTH_REFRESH_REUSE_GRACE_SECONDS=0`, default and enforced outside `local`/`testing`)**: ANY reuse of a consumed token — including immediately after rotation — immediately revokes the entire `session_id`, logs a warning, and returns `401`. No duplicate successor token is ever minted. Browser/SPA and mobile clients must serialize concurrent refresh attempts client-side (single-flight promise/mutex).
   - **Local/testing-only opt-in window**: non-zero `AUTH_REFRESH_REUSE_GRACE_SECONDS` is permitted strictly in `local`/`testing` (rejected at bootstrap in `staging`/`production`), where replaying only `previous_token_hash` within the window returns `401` without revoking the active session (still never minting a second token branch).

### Cookie & SPA CORS Configuration
For browser SPAs using `withCredentials: true` (e.g., React + Axios):
- Set explicit origins (`CORS_ALLOWED_ORIGINS=https://app.example.com`) and `CORS_SUPPORTS_CREDENTIALS=true`.
- `AUTH_REFRESH_COOKIE_SECURE` is forced to `true` outside explicit `local`/`testing` environments (including `staging`, `prod`, `production`, and unknown names) and defaults to `false` in `local`/`testing`.
- For mobile or non-browser API clients, set `AUTH_REFRESH_TRANSPORT=body` (or `both` when serving web + mobile simultaneously).

---

## 3. Role-Based Access Control (RBAC)

- **Fast Path (Default)**: `roles` and `permissions` are embedded in the short-lived 15-minute JWT access token and refreshed on every token rotation.
- **Fresh Lookup Mode**: Set `AUTH_RBAC_FRESH_LOOKUP=true` in `.env` when immediate mid-token permission revocation is required.
- **Route Middleware**:
  ```php
  $router->get('/users', [UserController::class, 'index'])
      ->middleware(['auth', 'permission:users.read']);

  $router->delete('/users/{id}', [UserController::class, 'destroy'])
      ->middleware(['auth', 'role:admin']);
  ```
  Supports OR syntax (`role:admin|manager`, `permission:users.write|roles.manage`). Unauthenticated callers receive `401`; authenticated callers lacking privileges receive `403 Forbidden`.

---

## 4. Automated Security Regression Gate

[tests/Feature/SecurityHardeningTest.php](../tests/Feature/SecurityHardeningTest.php) dynamically inspects **every** registered route in `Router::listRoutes()` and fails CI if any non-public endpoint omits `auth` or any public write endpoint omits `throttle`, and verifies CORS credentials fail closed on `*`.


---

## 5. Browser & Native Refresh Clients

For cookie-based login, OTP verification, refresh, and logout, the API checks the browser's Origin before minting, rotating, or revoking a cookie session (`CookieIssuanceOriginMiddleware` on `/login` and `/verify-otp`; `RefreshCookieOriginMiddleware` on `/refresh` and `/logout`). A missing Origin falls back to the origin of Referer. A missing pair, opaque Origin or untrusted origin returns 403. A supplied Origin takes precedence over Referer. Configure `APP_URL` as the externally visible API URL. This comparison uses configured origins and ignores forwarded Host headers.

For an SPA at `https://spa.example.test` calling `https://api.example.test`, enable CORS credentials, set `CORS_ALLOWED_ORIGINS=https://spa.example.test`, and send `credentials: 'include'` on login, refresh and logout. Use exact origins including any non-default port. Keep the cookie host-only unless multiple hosts genuinely need it. Same-site HTTPS subdomains can use Lax. Cross-site cookies require None and Secure, and browser third-party-cookie settings may still prevent delivery. Production forces Secure. All refresh cookies are HttpOnly. [MDN cookie attributes](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Set-Cookie)

For native clients, choose body transport and send the refresh token explicitly. Headerless body-only refresh and bearer-only logout work without a cookie. A client that deliberately sends a refresh cookie must supply a trusted origin, including in mixed transport mode. CORS response headers alone cannot authorize a state change. [OWASP CSRF prevention](https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html)
