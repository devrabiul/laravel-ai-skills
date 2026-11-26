# Sessions, Authentication, CSRF, Sanctum and Passport Debugging

Official docs (swap the version segment to match the app):
- Authentication: https://laravel.com/docs/12.x/authentication
- Session: https://laravel.com/docs/12.x/session
- CSRF: https://laravel.com/docs/12.x/csrf
- Sanctum: https://laravel.com/docs/12.x/sanctum
- Passport: https://laravel.com/docs/12.x/passport

Never paste session IDs, cookies, bearer tokens, or password hashes into your answer. Describe them
("a 40-char token was sent") instead.

## Session not persisting / login loop

Symptoms: user logs in, gets redirected, appears logged out; 419 on every form; flash messages lost.

Check:
1. **Driver and storage**: `SESSION_DRIVER` (`database` is the 11+ default and needs the `sessions`
   table; `file` writes to `storage/framework/sessions`, which must be writable).
2. **Multiple servers**: `file` sessions are per-server. Behind a load balancer use `database`,
   `redis`, or sticky sessions.
3. **Cookie attributes** in `config/session.php` / `.env`:
   - `SESSION_DOMAIN`: must match the host (or `.example.com` for subdomains). A wrong value means
     the browser silently rejects the cookie.
   - `SESSION_SECURE_COOKIE=true` on plain `http://` means the browser never sends it back.
   - `same_site`: `lax` (default) blocks the cookie on cross-site POSTs; `none` requires `secure`.
   - `SESSION_COOKIE` name collisions between apps on the same domain.
4. **HTTPS behind a proxy**: without trusted proxies Laravel thinks the request is HTTP, can generate
   `http://` redirects, and secure-cookie logic disagrees with the browser.
5. **APP_KEY changed or differs between servers**: cookies cannot be decrypted → new session every
   request.
6. **Session regenerated or invalidated too often**: custom middleware calling
   `session()->invalidate()`, or `Auth::logoutOtherDevices()` misuse.
7. **Session serialization** (Laravel 13 skeleton sets `serialization => 'json'`): switching an
   existing app from `php` to `json` invalidates all active sessions; objects stored in the session
   will no longer round-trip.
8. **Guard mismatch**: logging in with one guard (`Auth::guard('admin')`) and protecting routes with
   `auth` (default `web` guard), or a `provider` pointing at the wrong model.
9. **`remember_token` column missing**: "remember me" fails with a column error.

Use browser devtools (Application → Cookies, Network → response `Set-Cookie`) to see *why* a cookie
was rejected: the browser states the reason.

## 419 checklist (web)

1. The form has `@csrf` (or the JS sends `X-CSRF-TOKEN` from `<meta name="csrf-token">`, or Axios
   sends `X-XSRF-TOKEN` from the `XSRF-TOKEN` cookie).
2. The session cookie survives (see above): a token mismatch is very often a session problem.
3. The page was not open longer than `SESSION_LIFETIME`.
4. Cached full pages (CDN/page cache) serve a stale token to everyone: exclude forms from caching.
5. `php artisan config:cache` was run with wrong values (check `bootstrap/cache/config.php` age).
6. Laravel 13 `PreventRequestForgery` also checks `Sec-Fetch-Site`/origin. Cross-origin form posts
   that used to pass may now be rejected; read the 13.x CSRF docs before changing its options.

Do not remove CSRF protection for user-facing routes to fix 419.

## Sanctum

Sanctum has two independent modes. Identify which one the client uses before debugging.

### SPA (cookie / session) authentication
Required pieces:
- The SPA and API share a top-level domain (e.g. `app.example.com` + `api.example.com`).
- `SANCTUM_STATEFUL_DOMAINS` includes the SPA's host **with port** in local dev
  (`localhost:5173`, `localhost:3000`).
- Stateful middleware on API routes: Laravel 11+ `->withMiddleware(fn ($m) => $m->statefulApi())`;
  Laravel 10 adds `EnsureFrontendRequestsAreStateful` to the `api` group in `app/Http/Kernel.php`.
- The SPA first calls `GET /sanctum/csrf-cookie`, then sends requests with credentials
  (`axios.defaults.withCredentials = true` and `withXSRFToken = true` in Axios 1.6+; `fetch(..., { credentials: 'include' })`).
- CORS: `config/cors.php` (publish with `php artisan config:publish cors` on 11+) must have
  `supports_credentials => true`, include the relevant paths (`api/*`, `sanctum/csrf-cookie`, login
  route), and list the exact SPA origin. `*` origins cannot be used with credentials in browsers.
- `SESSION_DOMAIN` set so the cookie is shared (e.g. `.example.com`).
- Routes protected with `auth:sanctum`.

Symptoms → cause:
- 419 on login: CSRF cookie not obtained/sent, or domain not stateful.
- 401 after successful login: domain not in `SANCTUM_STATEFUL_DOMAINS`, so Sanctum falls back to
  token auth; or the session cookie was rejected (domain/secure/SameSite).
- CORS error in browser console: preflight fails or `Access-Control-Allow-Credentials` missing.

### API token authentication
- Client sends `Authorization: Bearer <id>|<token>`. Proxies/servers that strip the `Authorization`
  header (some Apache/FastCGI setups) cause 401: Laravel's default `public/.htaccess` includes a
  rule to pass it through; custom configs may not.
- Model uses the `Laravel\Sanctum\HasApiTokens` trait; `personal_access_tokens` table exists
  (`php artisan install:api` on 11+ publishes it).
- Token expired: `config/sanctum.php` `expiration` (minutes) or token-level `expires_at`.
- Abilities: `$user->tokenCan('ability')`; ability middleware must be registered as aliases
  (`abilities` → `CheckAbilities`, `ability` → `CheckForAnyAbility`). Namespace and registration
  differ across Sanctum major versions; check the installed version's docs.
- Requests from a stateful domain are authenticated by session first, so a Bearer token sent from
  the SPA origin may be ignored.

## Passport

- `php artisan passport:keys` generates `storage/oauth-private.key` / `oauth-public.key`. Missing or
  unreadable keys → "Key path ... does not exist or is not readable". Keys can also be supplied via
  `PASSPORT_PRIVATE_KEY` / `PASSPORT_PUBLIC_KEY`. Keys must not be world-readable, and must be the same
  on every server, or tokens issued by one server fail on another.
- Do not regenerate keys on a live app without understanding the consequence: all issued tokens
  become invalid. `passport:keys --force` overwrites keys.
- Grant types: since Passport 12 the password grant is disabled by default and must be enabled with
  `Passport::enablePasswordGrant()`; the implicit grant is enabled with `Passport::enableImplicitGrant()`.
  The docs recommend other grants instead. Check the installed major version's upgrade guide.
- `invalid_client`: wrong client ID/secret, secret hashed (`Passport::hashClientSecrets()`) but the
  client uses an old plain secret, or wrong grant type for the client.
- Guard: `config/auth.php` `api` guard with `driver => 'passport'`; routes use `auth:api`.
- Token lifetimes: `Passport::tokensExpireIn()`, `refreshTokensExpireIn()`.
- `Laravel\Passport\HasApiTokens` (not Sanctum's) must be on the user model.

## Validation errors in APIs

- 422 JSON only when the request expects JSON. Ensure clients send `Accept: application/json`; or use
  `$exceptions->shouldRenderJsonWhen(...)` (11+) to force JSON for `api/*`.
- 302 redirects on API calls are almost always validation or authentication redirects for a client
  that did not ask for JSON.
- For `AuthenticationException`, Laravel 11+ uses `$middleware->redirectGuestsTo(...)`; Laravel 10
  uses `App\Http\Middleware\Authenticate::redirectTo()`. Returning `null` for JSON requests gives 401.
