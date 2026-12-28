# Security Architecture

Security controls are built directly into Larapix's HTTP pipeline, `Auth` module, and core services rather than bolted on after the fact.

---

## 1. Default Security Posture

| Control | Default | Implementation |
| --- | --- | --- |
| **Exception Sanitization** | **ON** | `ExceptionRenderer` hides SQL, stack traces, secrets, and file paths whenever `APP_DEBUG=false`. |
| **Request Correlation ID** | **ON** | `HttpKernel::handle()` validates incoming UUIDs once per request (blocking header/log forging) or generates RFC 9562 UUIDv7, propagating `X-Request-Id` on every request/response header and Monolog log record, plus `meta.request_id` on error JSON responses. |
| **Security Headers** | **ON** | `SecurityHeadersMiddleware` sets `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy`; `ResponseEmitter` strips `X-Powered-By`. |
| **Trusted Proxies** | **Fail-Closed** | `TrustedProxiesMiddleware` ignores `X-Forwarded-*` unless `TRUSTED_PROXIES` is explicitly configured, and resets trusted proxy state per request. |
| **CORS** | **Config-Driven & Fail-Closed** | `CorsMiddleware` handles empty `204` preflight, exposes `X-Request-Id`, preserves CORS headers on `4xx`/`5xx` errors, supports `CORS_SUPPORTS_CREDENTIALS`, and fails closed (never reflects origins) if `*` is paired with credentials. |
| **Rate Limiting** | **Opt-In Route (`throttle`)** | `RateLimitMiddleware` backed by `CacheRateLimiterStore` (`RATE_LIMIT_STORE=cache`, sharing best-effort fixed-window counters across local workers using the same file store; array counters are process-local) emitting `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `Retry-After`, and `429`. For strict multi-replica limits, enforce at the ingress or bind an atomic Redis `RateLimiterStoreInterface`. |
| **API Key Auth** | **Opt-In Route (`api.key`)** | `ApiKeyMiddleware` reads headers **only** (never query strings) and compares keys using constant-time `hash_equals()`. |
| **Session-Bound JWT Auth** | **Opt-In Route (`auth`)** | `FirebaseJwtTokenService` + `JwtAuthGuard` fail closed on missing/short `JWT_SECRET` (< 32 chars), restrict allowed algorithms (`HS256`/`HS384`/`HS512`), require `exp`, `iat` (`exp > iat`), exact `iss === JWT_ISSUER`, optional `JWT_AUDIENCE` (`aud`), and verify `(sid, user_id, sha256(token))` + `users.is_active` against `credentials.refresh_sessions` when `AUTH_STATEFUL_ACCESS_TOKEN=true` (default) for instant revocation. |
| **Refresh Sessions & HttpOnly Cookie** | **ON (`Auth` module)** | One row per device session in `credentials.refresh_sessions` (`session_id` UUIDv7, `token_hash`, `previous_token_hash`, `rotated_at`, `access_token_hash`, `ip_address`, `user_agent`). Configurable transport (`AUTH_REFRESH_TRANSPORT=cookie\|body\|both`, default `cookie` via HttpOnly `larapix_rt`), `AUTH_MAX_SESSIONS=2` oldest-session eviction, in-place CAS rotation, zero-Redis 30s reuse grace window, and `auth:prune-tokens`. |
| **2-Step Login OTP & Turnstile** | **OFF by default** | Configurable via `AUTH_OTP_ENABLED=false` (DB-backed `credentials.auth_otps`, resend cooldown, increment-before-compare brute-force guard, atomic single-use consume, pluggable `OtpDeliveryInterface` fail-closed in production) and `AUTH_TURNSTILE_ENABLED=false` (`CloudflareTurnstileVerifier` via native `ext-curl`). |
| **RBAC Authorization** | **Opt-In Route (`role`, `permission`)** | Normalized `credentials.{roles, permissions, role_permissions, user_roles}` tables, least-privilege `user` role on registration, `role:admin\|manager` & `permission:users.write` middleware, plus optional `AUTH_RBAC_FRESH_LOOKUP=true`. |
| **Log Redaction** | **ON** | `SensitiveDataRedactor` recursively redacts sensitive keys (`password`, `token`, `authorization`, `x-api-key`, `secret`, etc.) before writing logs. |
| **Encryption & Hashing** | **Fail-Closed** | `BcryptPasswordHasher` (`BCRYPT_ROUNDS=12`) and `AesEncrypterAdapter` (strict 32-byte `APP_KEY`). |

---

## 2. Authentication, Refresh Sessions, OTP & Turnstile

### Endpoints

| Method & URI | Middleware | Behavior |
| --- | --- | --- |
| `POST /api/v1/auth/login` | `throttle:10,60` | Verifies Turnstile (if `AUTH_TURNSTILE_ENABLED=true`) and email + password + `is_active` (constant-time dummy bcrypt on unknown email). When `AUTH_OTP_ENABLED=false`: creates session in `credentials.refresh_sessions`, sets HttpOnly cookie (in `cookie`/`both` mode), and returns `{ access_token, token_type, expires_in, user }`. When `AUTH_OTP_ENABLED=true`: issues 6-digit OTP and returns `{ otp_required: true, expires_in }`. |
| `POST /api/v1/auth/send-otp` | `throttle:10,60` | Fintools-compatible endpoint to trigger/resend a 6-digit login OTP (requires `AUTH_OTP_ENABLED=true`, valid password, and Turnstile when enabled). |
| `POST /api/v1/auth/verify-otp` | `throttle:10,60` | Validates `{ email, otp }` with atomic single-use consumption, creates session, sets HttpOnly cookie, and returns `{ access_token, token_type, expires_in, user }`. |
| `POST /api/v1/auth/refresh` | `RefreshCookieOriginMiddleware`, `throttle:20,60` | Validates trusted `Origin`/`Referer` when a refresh cookie is presented, reads refresh token from HttpOnly cookie and/or JSON body according to `AUTH_REFRESH_TRANSPORT`, performs in-place CAS rotation updating `token_hash` & `access_token_hash`, reloads fresh RBAC roles/permissions, rotates cookie, and returns `{ access_token, token_type, expires_in }`. |
| `POST /api/v1/auth/logout` | `RefreshCookieOriginMiddleware`, `throttle:20,60` | Works even when the access token has expired (no `auth` middleware): validates trusted `Origin`/`Referer` when a refresh cookie is presented, revokes the session via expired `Authorization: Bearer` (signature/iss/aud verified with expiry ignored) and/or refresh cookie/body, clears the HttpOnly cookie only when presented, and returns `200`. |
| `POST /api/v1/auth/logout-all` | `auth` | Revokes all active sessions for the authenticated user and clears the HttpOnly cookie. |
| `POST /api/v1/auth/change-password` | `auth` | Verifies `current_password`, enforces `different:current_password`, updates password hash, immediately revokes all active sessions, and clears the HttpOnly cookie. |
| `GET /api/v1/auth/me` | `auth` | Returns authenticated `id`, `email`, `name`, `roles`, and `permissions`. |
| `GET /api/v1/auth/roles` | `auth`, `permission:roles.manage` | Lists configured roles and their permission slugs. |
| `PUT /api/v1/auth/users/{id}/roles` | `auth`, `permission:roles.manage` | Replaces a user's roles (validates user and role slugs exist). |

### Refresh Rotation, Session Limit & Reuse Grace Window
1. Each login creates **one row** in `credentials.refresh_sessions` with a UUIDv7 `session_id`, `token_hash`, and `access_token_hash`. If active sessions reach `AUTH_MAX_SESSIONS` (default `2`), the oldest active session is evicted first.
2. When `AUTH_STATEFUL_ACCESS_TOKEN=true` (default), `JwtAuthGuard` verifies the JWT signature/claims and confirms the exact `(sid, user_id, sha256(access_token))` row is unrevoked, unexpired, and owned by an active user (`is_active = true`). Database errors propagate as `5xx` (never `401`) so transient DB blips do not force-logout active clients.
3. Refreshing performs an atomic **in-place Compare-and-Swap `UPDATE`**: moving the old `token_hash` into `previous_token_hash`, recording `rotated_at = NOW()`, and installing the new `token_hash` and `access_token_hash` (immediately invalidating the previous access token).
4. If `previous_token_hash` is replayed:
   - Within `AUTH_REFRESH_REUSE_GRACE_SECONDS` (default `30s`): rejected with `401` without revoking the active session (tolerates lost responses or parallel browser tabs).
   - After `30s`: treated as stolen-token replay — revokes the entire `session_id`, logs a warning, and returns `401`.

### Cookie & SPA CORS Configuration
For browser SPAs using `withCredentials: true` (e.g., React + Axios):
- Set explicit origins (`CORS_ALLOWED_ORIGINS=https://app.example.com`) and `CORS_SUPPORTS_CREDENTIALS=true`.
- `AUTH_REFRESH_COOKIE_SECURE` is forced to `true` whenever `APP_ENV=production` (cannot be overridden to `false` in production) and defaults to `false` in `local`/`testing`.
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

For cookie refresh and logout, the API checks the browser's Origin before rotating or revoking a session. A missing Origin falls back to the origin of Referer. A missing pair, opaque Origin or untrusted origin returns 403. A supplied Origin takes precedence over Referer. Configure `APP_URL` as the externally visible API URL. This comparison uses configured origins and ignores forwarded Host headers.

For an SPA at `https://spa.example.test` calling `https://api.example.test`, enable CORS credentials, set `CORS_ALLOWED_ORIGINS=https://spa.example.test`, and send `credentials: 'include'` on login, refresh and logout. Use exact origins including any non-default port. Keep the cookie host-only unless multiple hosts genuinely need it. Same-site HTTPS subdomains can use Lax. Cross-site cookies require None and Secure, and browser third-party-cookie settings may still prevent delivery. Production forces Secure. All refresh cookies are HttpOnly. [MDN cookie attributes](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Set-Cookie)

For native clients, choose body transport and send the refresh token explicitly. Headerless body-only refresh and bearer-only logout work without a cookie. A client that deliberately sends a refresh cookie must supply a trusted origin, including in mixed transport mode. CORS response headers alone cannot authorize a state change. [OWASP CSRF prevention](https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html)
