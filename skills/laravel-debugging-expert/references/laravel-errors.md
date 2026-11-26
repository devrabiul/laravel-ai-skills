# Laravel Errors, HTTP Status Codes, Routes and Middleware

Use this reference to interpret exceptions and HTTP failures. Always confirm with the actual
log entry before acting.

Official docs:
- Errors: https://laravel.com/docs/12.x/errors
- Routing: https://laravel.com/docs/12.x/routing
- Middleware: https://laravel.com/docs/12.x/middleware
- CSRF: https://laravel.com/docs/12.x/csrf
- Validation: https://laravel.com/docs/12.x/validation
- Authorization: https://laravel.com/docs/12.x/authorization

(Replace `12.x` with `10.x`, `11.x` or `13.x` to match the installed version.)

## Reading a stack trace

1. Read the **exception class and message** first. The class tells you the subsystem
   (`QueryException` → database, `AuthorizationException` → policy/gate,
   `TokenMismatchException` → CSRF/session, `BindingResolutionException` → container).
2. Find the **first frame inside `app/`** (or `routes/`, `resources/views/`, `database/`).
   Frames in `vendor/laravel/framework` are usually where the error was *detected*, not caused.
3. For views, compiled templates live in `storage/framework/views/<hash>.php`; the log usually
   includes the original Blade path in `(View: /path/to/view.blade.php)`.
4. Look for `Previous exception` / `#0` chains: the earliest exception is often the real cause
   (e.g. a `PDOException` wrapped in a `QueryException`, wrapped in a `ViewException`).
5. Note the request context (URL, user ID if logged) but redact personal data in your report.

Common exception → meaning:

| Exception | Usual meaning |
|---|---|
| `Illuminate\Database\QueryException` | SQL failed; read the `SQLSTATE` code (see database-debugging.md) |
| `Illuminate\Database\Eloquent\ModelNotFoundException` | `findOrFail`/`firstOrFail`/route model binding found no row → rendered as 404 |
| `Illuminate\Database\Eloquent\RelationNotFoundException` | `with('name')` / `load('name')` refers to a method that does not exist on the model |
| `Illuminate\Database\LazyLoadingViolationException` | `Model::preventLazyLoading()` is on and code lazy-loaded a relation (N+1 guard working as intended) |
| `Illuminate\Database\Eloquent\MassAssignmentException` | Attribute not in `$fillable` (or in `$guarded`) |
| `Illuminate\Database\Eloquent\MissingAttributeException` | `Model::preventAccessingMissingAttributes()` is on and the attribute was not selected |
| `Illuminate\Contracts\Container\BindingResolutionException` | Container cannot build a class: interface not bound, unresolvable primitive constructor param, typo in class name |
| `Illuminate\Auth\AuthenticationException` | Not logged in → redirect to `login` route (web) or 401 JSON |
| `Illuminate\Auth\Access\AuthorizationException` | Policy/Gate denied → 403 |
| `Illuminate\Session\TokenMismatchException` | CSRF token missing/invalid/expired → 419 |
| `Illuminate\Validation\ValidationException` | Validation failed → redirect back with errors (web) or 422 JSON |
| `Illuminate\Http\Exceptions\ThrottleRequestsException` | Rate limiter hit → 429 |
| `Symfony\...\NotFoundHttpException` | No route matched, or `abort(404)` |
| `Symfony\...\MethodNotAllowedHttpException` | Route exists for another HTTP method → 405 |
| `Illuminate\Routing\Exceptions\InvalidSignatureException` | Signed URL invalid or expired → 403 |
| `Illuminate\Encryption\MissingAppKeyException` | `APP_KEY` empty or config cached without it |
| `Illuminate\Contracts\Encryption\DecryptException` ("The MAC is invalid") | Data encrypted with a different `APP_KEY`; key rotated or differs between servers |
| `ErrorException: Attempt to read property "x" on null` | A relation/lookup returned `null`; find *why* it is null, do not just add `?->` |
| `TypeError` / `ArgumentCountError` | Signature mismatch, often after a package upgrade or PHP version change |
| `Error: Class "X" not found` | Autoload issue, namespace typo, filename case (see deployment-debugging.md) |

## HTTP status codes

### 500 Internal Server Error
1. Read the log. If the log is empty, Laravel may be unable to write it (permissions) or the
   error happens before Laravel boots (web server/PHP-FPM log, `php -l` syntax errors, missing
   `vendor/autoload.php`).
2. Check `APP_KEY` is set (`MissingAppKeyException`).
3. Check `storage/` and `bootstrap/cache/` are writable by the PHP-FPM user.
4. Check for stale `bootstrap/cache/config.php` after `.env` changes.
5. Check PHP version and extensions match `composer.json` (`composer check-platform-reqs`).

### 403 Forbidden
- `AuthorizationException`: identify the policy method and inputs. Policies are auto-discovered
  when `App\Models\Post` ↔ `App\Policies\PostPolicy`; otherwise they must be registered
  (`Gate::policy()` in a service provider; Laravel 10 also used the `$policies` array in
  `AuthServiceProvider`).
- A policy method receiving a guest returns `false` unless the user parameter is nullable
  (`?User $user`).
- `Gate::before()` / policy `before()` returning `false` denies everything.
- `can:` route middleware or `->can()` route method; `authorizeResource()` in a constructor
  (Laravel 10 controllers) maps resource methods to policy methods.
- **Laravel 11+ base controller is empty**: `$this->authorize()` only exists if the controller uses
  the `Illuminate\Foundation\Auth\Access\AuthorizesRequests` trait. Use `Gate::authorize()` instead.
- `verified` middleware (email not verified) and `password.confirm` redirect rather than 403.
- `InvalidSignatureException`: the URL was generated with `http://` but the request arrives as
  `https://` (or vice versa) because proxies are not trusted, or query parameters were altered,
  or the link expired.
- A 403 without a Laravel log entry often comes from the web server (directory listing denied,
  `deny` rules, wrong document root) or a WAF/CDN.

### 404 Not Found
1. `php artisan route:list --path=<segment>` (add `-v` to show middleware; `--method=`,
   `--name=`, `--except-vendor` filters also exist).
2. **Route order**: `/posts/{post}` declared before `/posts/create` captures `create` as a parameter.
   The symptom can also be a *wrong 200 response* (the wildcard handler runs), not a 404.
   `route:list` sorts by URI by default, so it can look correctly ordered: read the route file or
   compare the `file:line` shown per route. Fix by declaring literal routes first or constraining the
   wildcard (`->whereNumber('post')`, `->where('post', '[0-9]+')`).
3. **Stale route cache**: `bootstrap/cache/routes-v7.php` exists but new routes were added.
   `php artisan route:clear` (safe; just deletes the cache file) or re-run `route:cache`.
4. **Route model binding**: `ModelNotFoundException` → 404. Check the key (`{post:slug}`),
   soft-deleted rows (need `->withTrashed()` on the route), and scoped bindings
   (`/users/{user}/posts/{post}` with `->scopeBindings()` requires the child to belong to the parent).
5. Laravel 11+: `routes/api.php` does not exist until `php artisan install:api` is run; API routes
   are prefixed `/api` by default.
6. If every route except `/` 404s: web server document root is not `public/`, or rewrites are
   missing (Nginx `try_files $uri $uri/ /index.php?$query_string;`, Apache `mod_rewrite` +
   `AllowOverride All` for `public/.htaccess`).
7. Domain-constrained routes (`Route::domain()`); in Laravel 13 domain routes take precedence over
   non-domain routes.

### 405 Method Not Allowed
The URI exists for a different verb. HTML forms only send GET/POST: use `@method('PUT')`.
A redirect from `http` → `https` or trailing-slash rewrite can turn a POST into a GET.

### 419 Page Expired (CSRF)
See [auth-debugging.md](auth-debugging.md) for the full checklist. Short version:
- Form missing `@csrf`, or JS not sending `X-CSRF-TOKEN` / `X-XSRF-TOKEN`.
- Session cookie not stored or not sent back: `SESSION_DOMAIN` wrong, `SESSION_SECURE_COOKIE=true`
  on plain HTTP, `SameSite` settings with cross-site requests, cookie larger than browser limit.
- Session storage not shared across multiple servers (file driver behind a load balancer).
- Session lifetime expired (`SESSION_LIFETIME`), or session files cleaned by the OS.
- `APP_KEY` changed (session cookies can no longer be decrypted).
- Excluding routes from CSRF is only appropriate for third-party webhooks that use their own
  signature verification. Never "fix" 419 by excluding user-facing routes.
  - Laravel 10: `$except` in `app/Http/Middleware/VerifyCsrfToken.php`.
  - Laravel 11/12: `$middleware->validateCsrfTokens(except: ['stripe/*'])` in `bootstrap/app.php`.
  - Laravel 13: the middleware is `PreventRequestForgery` (adds `Sec-Fetch-Site` origin checks);
    `VerifyCsrfToken`/`ValidateCsrfToken` remain as deprecated aliases. Exclusions use
    `$middleware->preventRequestForgery(except: ['stripe/*'])`; the same method also accepts
    `originOnly:` and `allowSameSite:` options (see the 13.x CSRF docs).

### 422 Unprocessable Content
- Validation failed for a JSON request (`Accept: application/json` or `X-Requested-With`), body has
  `message` and `errors`. For non-JSON requests the same failure redirects back with a 302.
- An API client that does not send `Accept: application/json` gets a **302 redirect to the
  previous URL / home page** instead of 422: a common "my POST returns HTML" bug.
- Check the Form Request: `rules()`, `prepareForValidation()`, and `authorize()` (returning `false`
  gives 403, not 422).
- Nested arrays: `items.*.id`. `$request->validated()` only returns validated keys.

### 429 Too Many Requests
Named limiters are defined with `RateLimiter::for()` (in `AppServiceProvider::boot()` on 11+,
`RouteServiceProvider` on 10). Check the limiter key (`->by($request->user()?->id ?: $request->ip())`):
behind a proxy without trusted proxies every user shares the proxy IP.

### 503 Service Unavailable
Maintenance mode: `storage/framework/down` exists (file driver) or the cache-based maintenance driver
is active (`APP_MAINTENANCE_DRIVER`). `php artisan up` ends it. A 503 with no Laravel involvement
comes from the web server/load balancer (no healthy upstream).

## Routes and middleware

- Inspect: `php artisan route:list -v` shows the middleware stack per route.
- Where middleware is registered:
  - Laravel 10: `app/Http/Kernel.php` (`$middleware`, `$middlewareGroups`, `$middlewareAliases`).
  - Laravel 11+: `bootstrap/app.php` → `->withMiddleware(function (Middleware $middleware) { ... })`
    using `append()`, `prepend()`, `web(append: [...])`, `api(...)`, `alias([...])`,
    `priority([...])`, `trustProxies(at: ...)`, `redirectGuestsTo(...)`, `statefulApi()`.
- Middleware order matters: `StartSession` must run before anything that reads the session;
  `SubstituteBindings` resolves route models (authorization middleware that needs the model must run
  after it: Laravel's default priority list handles this unless overridden).
- A middleware that returns early without `$next($request)` stops the pipeline silently.
- Terminable middleware (`terminate()`) runs after the response is sent; errors there do not change
  the response but are logged.
- API routes are stateless: no session, no CSRF, no `auth` session guard unless `statefulApi()`
  (11+) / `EnsureFrontendRequestsAreStateful` (Sanctum on 10).
- Trusted proxies: behind a load balancer/CDN, configure `trustProxies` (11+) or
  `App\Http\Middleware\TrustProxies` (10). Symptoms when missing: `request()->secure()` false,
  generated URLs with `http://`, mixed-content warnings, redirect loops, invalid signatures,
  wrong client IP in rate limiters and logs.

## Exception handler

- Laravel 10: `app/Exceptions/Handler.php` → `register()` with `$this->reportable(...)`,
  `$this->renderable(...)`, `$dontReport`, `$dontFlash`.
- Laravel 11+: `bootstrap/app.php` → `->withExceptions(function (Exceptions $exceptions) { ... })`
  with `$exceptions->report(...)`, `->render(...)`, `->dontReport(...)`, `->dontFlash(...)`,
  `->shouldRenderJsonWhen(...)`.
- A custom `render()` that returns a generic response can hide the real error: check it when the
  log and the response disagree.
- If nothing is logged, check `LOG_CHANNEL`, `LOG_STACK` (11+), `LOG_LEVEL` (entries below the
  level are dropped), and that the log path is writable.
