# API Security: Sanctum, Passport, CORS and Rate Limiting

Official docs (swap the version segment):
- Sanctum: https://laravel.com/docs/12.x/sanctum
- Passport: https://laravel.com/docs/12.x/passport
- Rate limiting: https://laravel.com/docs/12.x/routing#rate-limiting
- CORS: https://laravel.com/docs/12.x/routing#cors
- API resources: https://laravel.com/docs/12.x/eloquent-resources
- OWASP API Security Top 10 (2023): https://owasp.org/API-Security/editions/2023/en/0x11-t10/

## Authentication on API routes

- Every non-public API route uses `auth:sanctum` / `auth:api` (Passport) or equivalent.
- Laravel 11+: `routes/api.php` exists only after `php artisan install:api`; check `bootstrap/app.php`
  for the API prefix and middleware group.
- Mixed auth: Sanctum authenticates via session for requests from `SANCTUM_STATEFUL_DOMAINS`, else
  via bearer token. An overly broad stateful domain list (wildcards, untrusted hosts) lets those
  origins use the victim's session cookies.

## Sanctum tokens

- Tokens are stored as SHA-256 hashes in `personal_access_tokens`; the plain-text token is shown once.
  Finding if the app stores or logs plain-text tokens elsewhere.
- **Expiration**: `config/sanctum.php` `expiration` (minutes) is `null` by default (no expiry) for
  tokens. For sensitive APIs set an expiry or pass `expiresAt` when creating tokens. Schedule
  `php artisan sanctum:prune-expired --hours=24`.
- **Abilities**: `createToken('name', ['orders:read'])` and check with `tokenCan()` or the
  `abilities`/`ability` middleware. Tokens created with `['*']` for third-party integrations are
  over-privileged.
- Note that `tokenCan()` returns `true` for session-authenticated (SPA) requests via
  `TransientToken`. Authorization must still use policies.
- **Revocation**: on password change, account compromise, user deletion, role change. Users should
  be able to see/revoke their tokens.
- **Token prefix**: recent Sanctum releases ship a `token_prefix` option in the published
  `config/sanctum.php` (not covered in the main docs page; check your published config) that helps
  secret scanners detect leaked tokens.
- Tokens must not be passed in query strings (they end up in logs, browser history, Referer).

## Passport

- Keys (`storage/oauth-*.key` or `PASSPORT_*_KEY` env) not committed, not world-readable.
- Prefer authorization code + PKCE for public clients. Password and implicit grants are discouraged
  (and disabled by default in recent Passport majors).
- Scopes defined and enforced (`scopes`/`scope` middleware, `tokenCan`).
- Token lifetimes configured (`Passport::tokensExpireIn`, `refreshTokensExpireIn`,
  `personalAccessTokensExpireIn`); defaults are long.
- Client secrets hashed (`Passport::hashClientSecrets()`) where supported.
- Redirect URIs exact-match; no wildcard or attacker-controllable redirect.

## Object-level and property-level authorization (OWASP API1 / API3)

- API resources returning models directly (`return $user;`) expose every non-hidden attribute.
  Use `JsonResource` classes with explicit fields.
- Filtering/sorting/including relations from query parameters (`?include=user.password_resets`)
  must be allow-listed (e.g. `spatie/laravel-query-builder` allowed includes/filters).
- Update endpoints: `$request->validated()` only; never `$request->all()`.

## Rate limiting and resource consumption (OWASP API4)

- Define limiters (`RateLimiter::for(...)`) and apply `throttle:<name>` to login, token issuance,
  password reset, OTP, search, export, and other expensive endpoints.
- Check that the API route group actually has throttle middleware (`throttle:api` or a named limiter);
  on Laravel 11+ look in `bootstrap/app.php` (the middleware configurator offers `throttleApi()`) and
  on Laravel 10 in the `api` group of `app/Http/Kernel.php`.
- Key limiters by user ID when authenticated, IP otherwise. Behind proxies, configure trusted proxies
  or every client shares one IP (either blocking everyone or no effective limit if the header is
  spoofable: trust only your proxies, never `*` when the app is directly reachable).
- Cap pagination sizes and request body sizes; validate array lengths (`'ids' => 'array|max:100'`).
- Limiter storage uses the default cache store; with the `array` store limits never persist.

## CORS

`config/cors.php` (published on 11+ with `php artisan config:publish cors`):
- `allowed_origins => ['*']` is fine for public, unauthenticated, read-only APIs.
- `supports_credentials => true` with `allowed_origins => ['*']`: the underlying CORS library
  responds with the requesting `Origin` instead of `*` when credentials are supported (verify for
  the installed version by sending a request with an arbitrary `Origin` header to a local
  instance). That allows any site to make credentialed requests and read responses → High for
  cookie-authenticated APIs.
- `allowed_origins_patterns` regexes must be anchored (`#^https://([a-z0-9-]+\.)?example\.com$#`):
  an unanchored `example.com` matches `example.com.attacker.net`.
- `paths` should cover only the API/Sanctum routes that need CORS.

## Webhooks and signed requests

- Incoming webhooks: verify provider signatures with `hash_equals`, check timestamps to prevent
  replay, exclude only those exact routes from CSRF.
- Signed URLs (`URL::signedRoute`, `temporarySignedRoute`) for unauthenticated actions; validate
  with the `signed` middleware; set expiry.

## GraphQL / JSON:API

- Query depth/complexity limits (Lighthouse), field-level authorization (`@can`), introspection in
  production as appropriate.
- Laravel 13 JSON:API resources: same property-level exposure concerns as API resources.
