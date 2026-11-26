# Laravel 10–13 Differences That Matter When Debugging

Source of truth: the release notes and upgrade guides for each version.
- https://laravel.com/docs/13.x/releases and https://laravel.com/docs/13.x/upgrade
- https://laravel.com/docs/12.x/upgrade
- https://laravel.com/docs/11.x/upgrade
- https://laravel.com/docs/10.x/upgrade

## Support status (per the 13.x release notes; policy: 18 months bug fixes, 2 years security fixes)

| Version | PHP | Released | Bug fixes until | Security fixes until |
|---|---|---|---|---|
| 10 | 8.1–8.3 | 2023-02-14 | 2024-08-06 | 2025-02-04 |
| 11 | 8.2–8.4 | 2024-03-12 | 2025-09-03 | 2026-03-12 |
| 12 | 8.2–8.5 | 2025-02-24 | 2026-08-13 | 2027-02-24 |
| 13 | 8.3–8.5 | 2026-03-17 | Q3 2027 | 2028-03-17 |

Laravel 10 and 11 no longer receive security fixes. When a bug is caused by a framework defect
fixed in a later version, say so and mention the upgrade path, but do not upgrade unasked.

## Where things live

| Concern | Laravel 10 (and upgraded apps that kept the structure) | Laravel 11+ skeleton |
|---|---|---|
| Middleware registration | `app/Http/Kernel.php` | `bootstrap/app.php` → `withMiddleware()` |
| Exception handling | `app/Exceptions/Handler.php` | `bootstrap/app.php` → `withExceptions()` |
| Route files and prefixes | `RouteServiceProvider` | `bootstrap/app.php` → `withRouting(web:, api:, commands:, health: '/up')` |
| Schedule | `app/Console/Kernel.php::schedule()` | `routes/console.php` (`Schedule::...`) or `withSchedule()` |
| Service providers list | `config/app.php` `providers` | `bootstrap/providers.php` |
| Rate limiters | `RouteServiceProvider::boot()` | `AppServiceProvider::boot()` |
| Policies registration | `AuthServiceProvider::$policies` (or auto-discovery) | Auto-discovery or `Gate::policy()` in `AppServiceProvider` |
| API routes | `routes/api.php` exists | Created by `php artisan install:api` (also installs Sanctum) |
| Broadcasting | `BroadcastServiceProvider` | `php artisan install:broadcasting` |
| Config files | All published | Many omitted; `php artisan config:publish <name>` publishes them |
| Base controller | Uses `AuthorizesRequests`, `ValidatesRequests` traits | Empty abstract class (no `$this->authorize()`) |

Laravel 11 apps upgraded from 10 are **not** required to adopt the new structure, so always check
which files exist.

## Defaults that changed in 11 (new skeletons)

- Default database: SQLite (`database/database.sqlite`).
- Default `SESSION_DRIVER`, `CACHE_STORE` and `QUEUE_CONNECTION`: `database` (tables created by the
  skeleton's `0001_01_01_*` migrations).
- Cache env variable `CACHE_DRIVER` → `CACHE_STORE`.
- `LOG_STACK` env controls channels of the `stack` logger.
- Column modification with `->change()` must re-specify all modifiers; Doctrine DBAL no longer used.
- `APP_PREVIOUS_KEYS` supports graceful encryption-key rotation.
- Password rehashing on login is automatic when the hashing cost changes.
- Health route `/up`.

## Laravel 12

Mostly a maintenance release with minimal breaking changes. Notable for debugging:
- New starter kits (React, Vue, Livewire) replace Breeze/Jetstream for new apps.
- From the 12.x upgrade guide: `HasUuids` generates UUIDv7 (ordered) values, the `image` validation rule
  no longer allows SVG by default (`image:allow_svg`), and the `local` disk root defaults to
  `storage/app/private` (previously `storage/app`). Read the guide when an upgrade coincides with the bug.

## Laravel 13 (requires PHP 8.3+)

High/medium impact changes from the upgrade guide:
- CSRF middleware renamed: `VerifyCsrfToken` → `Illuminate\Foundation\Http\Middleware\PreventRequestForgery`,
  with origin verification using `Sec-Fetch-Site`. `VerifyCsrfToken`/`ValidateCsrfToken` are deprecated
  aliases. Tests using `withoutMiddleware([VerifyCsrfToken::class])` should use `PreventRequestForgery::class`.
- `config/cache.php` `serializable_classes` defaults to `false`: cached PHP objects are not unserialized
  unless allow-listed.
- MySQL/MariaDB `upsert()` with an empty `uniqueBy` throws `InvalidArgumentException`.
- Cache/Redis default prefixes and session cookie names use hyphenated suffixes: set `CACHE_PREFIX`,
  `REDIS_PREFIX`, `SESSION_COOKIE` explicitly when upgrading to keep existing keys/sessions.
- New skeleton sets session `serialization` to `json`; switching an existing app invalidates sessions.
- Queue event properties renamed (`JobAttempted::$exception`, `QueueBusy::$connectionName`).
- Custom cache stores must implement `touch()`.
- Creating a model while it is booting throws `LogicException`.
- MySQL `DELETE ... JOIN` now compiles `ORDER BY`/`LIMIT`.
- Domain routes take precedence over non-domain routes.
- `symfony/polyfill-php85` may define global `array_first()`/`array_last()` on PHP < 8.5, conflicting
  with userland helpers of the same name.

When a bug appears right after an upgrade, read the upgrade guide section for the exact version jump
before debugging application code.
