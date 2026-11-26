# Caching Strategies, Isolation and Invalidation

Official docs (swap the version segment to match the app):
- Cache: https://laravel.com/docs/12.x/cache
- Atomic locks: https://laravel.com/docs/12.x/cache#atomic-locks
- Redis: https://laravel.com/docs/12.x/redis
- HTTP cache headers middleware: https://laravel.com/docs/12.x/responses#cache-control-middleware
- Helpers (`once`): https://laravel.com/docs/12.x/helpers#method-once

Cache only after fixing the underlying query when possible. Caching an N+1 page hides the problem
until the cache misses under load.

## Decide whether to cache

Cache when the data is: read far more than written, expensive to compute, tolerant of bounded
staleness, and **identical for everyone who shares the key**. Do not cache: authorization decisions
without their inputs in the key, CSRF tokens, one-time values, or data whose staleness causes
incorrect money/stock/permission outcomes.

## Key design and isolation

Include every input that changes the result:

```php
$key = sprintf('tenant:%d:user:%d:dashboard:v3:%s', $tenant->id, $user->id, app()->getLocale());
$stats = Cache::remember($key, now()->addMinutes(10), fn () => $this->buildStats($user));
```

- Per-user data → user ID in the key. Per-tenant → tenant ID. Role/permission-dependent output →
  include role/permission version or cache only the permission-independent part.
- Never cache a rendered page/response containing user data under a URL-only key.
- Version prefixes (`v3`) let you invalidate all keys of a shape after a code change.
- Keep keys short and deterministic; hash long inputs (`md5(json_encode($filters))`) after sorting.
- Different apps sharing one Redis must use distinct `CACHE_PREFIX` values.

## TTL and invalidation

Every cache needs a stated invalidation strategy:

| Strategy | When | Implementation |
|---|---|---|
| TTL only | Bounded staleness acceptable | `Cache::remember($k, $ttl, ...)` |
| Explicit forget on write | Must reflect writes quickly | `Cache::forget($k)` in the service/observer that writes, **after commit** (`DB::afterCommit(fn () => Cache::forget($k))`) |
| Versioned keys | Many keys depend on one entity | Store `post:{id}:version`; include it in dependent keys; increment on write |
| Tags | Group invalidation | `Cache::tags(['posts'])->...`, supported by `redis` and `memcached` stores only (not `file`, `database`, `dynamodb`) |

- `rememberForever` without an invalidation path is a bug waiting to happen.
- Forgetting inside a transaction that later rolls back, or before commit, allows a concurrent request
  to repopulate the cache with old data. Invalidate after commit.
- Avoid `Redis::keys('prefix*')` for invalidation in production (blocking O(N)); use tags, versioned
  keys, or `SCAN`.

## Stampede protection

When a hot key expires, many requests recompute it simultaneously.
- `Cache::flexible($key, [$freshSeconds, $staleSeconds], fn () => ...)` (Laravel 11+): serves stale
  data while refreshing in the background after the response.
- Atomic lock around recompute:
  ```php
  $value = Cache::get($key) ?? Cache::lock("lock:$key", 10)->block(5, function () use ($key) {
      return Cache::remember($key, 600, fn () => $this->expensive());
  });
  ```
  Locks require a store with lock support (`redis`, `database`, `memcached`, `dynamodb`, `file`, `array`);
  `file` and `array` locks are not shared across servers.
- Add jitter to TTLs of many similar keys so they do not expire together.

## Request-level memoization

- `once(fn () => ...)` (Laravel 11+) memoizes per object/request (careful with Octane: memoization is
  flushed between requests by the framework).
- Plain properties on a service class for per-request reuse; avoid static properties (leak across
  requests in Octane and across jobs in workers).

## Store selection

| Store | Notes |
|---|---|
| `redis` | Fast, shared, supports tags and locks. Use a separate DB/connection from queues/sessions so `cache:clear` cannot wipe them |
| `memcached` | Fast, shared, tags supported, no persistence |
| `database` | Laravel 11+ default; shared but adds DB load; fine for low traffic |
| `file` | Per-server; slow on network filesystems; no cross-server consistency |
| `array` | Per-process only (tests) |
| `octane` | Swoole-only in-memory table; per-server |

## What to cache (serialization)

- Prefer arrays/scalars or DTOs over full Eloquent models: models serialize relations and can be
  large; Laravel 13 new apps set `cache.serializable_classes => false`, so objects will not
  unserialize unless allow-listed.
- Large values (> 1 MB) in Redis slow every read; cache IDs or summaries instead.
- Never cache secrets or tokens in a shared cache without encryption and a strong reason.

## HTTP-level caching

- `SetCacheHeaders` middleware alias `cache.headers`:
  `->middleware('cache.headers:public;max_age=300;etag')` for **public**, user-independent responses.
- For authenticated responses use `private` (browser-only) or no caching. CDN caching of
  authenticated pages leaks data between users.
- ETags avoid sending bodies on unchanged content but still execute the controller unless you short-circuit.

## Measuring cache effectiveness

Track hit ratio (Pulse cache card, Redis `INFO stats` → `keyspace_hits`/`keyspace_misses`), the
cost of a miss, and memory usage/evictions (`evicted_keys`). A cache with a low hit ratio adds
latency and complexity: remove it.
