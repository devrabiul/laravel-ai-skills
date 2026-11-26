# 419 Page Expired after moving behind a load balancer

**Prompt**

> Since we moved production behind an AWS load balancer with two app servers, users randomly get
> "419 Page Expired" on login and some get logged out immediately. Laravel 11.

## What the skill does

1. **Versions and structure**: runs `php scripts/laravel-diagnose.php .`, which reports Laravel
   11.x, `bootstrap/app.php` style, `SESSION_DRIVER=file`, `SESSION_SECURE_COOKIE=true`, and
   `APP_URL=https://...`.
2. **Evidence**: no exception in `laravel.log` (a 419 is a handled `TokenMismatchException`). The
   browser devtools show `Set-Cookie` on login, but the next request goes to the other server.
3. **Hypotheses ranked**:
   - *Confirmed*: `SESSION_DRIVER=file`. Each server has its own `storage/framework/sessions`, so
     the session (and CSRF token) created on server A does not exist on server B.
   - *Hypothesis*: trusted proxies not configured. `request()->secure()` could be false behind the
     load balancer. Checked `bootstrap/app.php`: no `trustProxies()` call. This is a secondary
     issue (wrong scheme in generated URLs, rate limiter keyed by the load balancer's IP).
4. **Smallest safe fix** (after the user approves):
   - Move sessions to a shared store that already exists (Redis is already used for cache and
     queues): `SESSION_DRIVER=redis`, with a dedicated Redis connection/database so `cache:clear`
     cannot wipe sessions.
   - Add `$middleware->trustProxies(at: [...load balancer CIDRs...])` in `bootstrap/app.php`.
   - Explain the consequence: switching drivers logs everyone out once.
5. **Verification**: after deploying, `php artisan config:show session` on both servers shows the
   `redis` driver. Logging in and refreshing 20 times (alternating servers) gives no 419. The user
   ran these checks; the agent reports their results without inventing any.

## What it does not do

- It does not exclude the login route from CSRF.
- It does not enable `APP_DEBUG` on production.
- It does not run `cache:clear` (with a shared Redis DB that would wipe queues too).
