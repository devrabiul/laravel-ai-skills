# Runtime and Infrastructure: PHP-FPM, OPcache, Octane, Framework Caches, Assets, APIs, Concurrency

Official docs:
- Laravel deployment optimization: https://laravel.com/docs/12.x/deployment#optimization
- Octane: https://laravel.com/docs/12.x/octane
- Vite: https://laravel.com/docs/12.x/vite
- API resources: https://laravel.com/docs/12.x/eloquent-resources
- PHP-FPM config: https://www.php.net/manual/en/install.fpm.configuration.php
- OPcache config: https://www.php.net/manual/en/opcache.configuration.php
- OPcache preloading: https://www.php.net/manual/en/opcache.preloading.php

## Production basics (check these first)

| Check | Expected in production |
|---|---|
| `APP_DEBUG` | `false` (debug mode adds overhead and leaks data) |
| Framework caches | `php artisan optimize` during deploy (config, routes, events, views on 11+) |
| Composer autoloader | `composer install --no-dev --optimize-autoloader` (or `--classmap-authoritative` if no runtime class generation) |
| OPcache | Enabled for FPM (`opcache.enable=1`) |
| Debugbar / Telescope | Not installed in production, or disabled / heavily filtered. Debugbar's `enabled` setting follows `APP_DEBUG` unless `DEBUGBAR_ENABLED` / its config says otherwise, so `APP_DEBUG=true` plus Debugbar in `require` means it is collecting on every request |
| `QUEUE_CONNECTION` | Not `sync` for apps that queue slow work |
| `LOG_LEVEL` | Not `debug` on high-traffic apps (I/O cost) |
| Session/cache drivers | Shared fast store (Redis/Memcached/database) in multi-server setups |

`php -i` shows **CLI** settings; FPM can differ. Check FPM's effective config via the pool config
files, a protected status page, or `php-fpm -i` with the FPM ini.

## OPcache

Key settings (values are starting points; measure):
- `opcache.enable=1`
- `opcache.memory_consumption=256` (MB). Watch `opcache_get_status()` for `cache_full`/restarts.
- `opcache.max_accelerated_files=20000` or higher (Laravel + vendor easily exceed 10k files).
- `opcache.interned_strings_buffer=16`
- `opcache.validate_timestamps=0` in immutable deploys **requires reloading PHP-FPM on each deploy**,
  otherwise old code keeps running.
- JIT (`opcache.jit`, `opcache.jit_buffer_size`) helps CPU-bound code; typical I/O-bound Laravel
  requests see little gain. Measure before enabling.
- Preloading (`opcache.preload`) can help a little; it complicates deploys (FPM restart needed).

## PHP-FPM pool sizing

- `pm.max_children` ≈ (RAM available for PHP) ÷ (average worker RSS). Measure RSS with
  `ps -ylC php-fpm --sort:rss` under real load; do not guess.
- `pm = static` for dedicated servers with steady load; `dynamic` (tune `pm.start_servers`,
  `pm.min_spare_servers`, `pm.max_spare_servers`) for variable load; `ondemand` for low-traffic hosts.
- `pm.max_requests` (e.g. 500–1000) recycles workers to contain memory leaks.
- `server reached pm.max_children` in the FPM log = saturation. First find *why* requests are slow
  (DB, external API) before adding children; more children against a saturated DB makes it worse.
- `request_slowlog_timeout=5s` + `slowlog` reveal what slow requests are doing.
- Status page (`pm.status_path`) shows active/idle/queued processes (protect it).

## Laravel Octane

Octane (FrankenPHP, Swoole/Open Swoole, RoadRunner) boots the app once and serves many requests
per worker. Large gains for framework-boot-dominated requests; little gain when the DB dominates.

Before recommending Octane, check for state leaks (correctness risk):
- Singletons that capture the request, config, or authenticated user at construction time.
  Inject `Request` per call or resolve it lazily (`fn () => request()`).
- Static properties/arrays used as caches (grow forever, leak data across users).
- Modifying config at runtime (`config([...])`) persists into later requests.
- Global/third-party packages not Octane-compatible.
Operational: `--max-requests` to recycle workers, `octane:reload` on deploy, `--workers` sized by CPU,
`--task-workers` (Swoole) for `Octane::concurrently()`.

## Framework caches

- `config:cache`: biggest boot win; requires no `env()` calls outside config files.
- `route:cache`: requires no closure routes in older versions (closures are serializable in modern
  Laravel, but controller routes are still recommended).
- `event:cache`, `view:cache`: smaller wins; prevent first-hit compilation.
- Run them during deploy, not at runtime.

## API response optimization

- Paginate every list endpoint; cap `per_page` (`min($request->integer('per_page', 20), 100)`).
- Return only needed fields: API Resources with `whenLoaded()`/`whenCounted()`, sparse fieldsets.
- Compression (gzip/brotli) at the web server or CDN.
- HTTP caching for public responses (`cache.headers` middleware, ETags), never for user-specific
  responses on shared caches.
- Avoid N+1 inside resources (see eloquent-optimization.md).
- Defer slow side effects (`defer()` on 11+, queues).

## Assets and frontend loading

- Production build: `npm run build` (Vite) with hashed filenames; serve `public/build` with long
  `Cache-Control: max-age` + `immutable` from the web server or CDN.
- `@vite([...])` emits only the entry points you pass; split rarely-used pages into separate entries
  or dynamic imports.
- Laravel 11+ supports Vite asset prefetching (`Vite::prefetch(concurrency: 3)` in a service provider)
  to load chunks for likely next navigations.
- Images: correct dimensions, modern formats, `loading="lazy"`, CDN (`ASSET_URL`).
- Remove `public/hot` from production servers (forces dev-server URLs).
- Livewire: avoid `wire:model.live` on every keystroke for expensive components (debounce), use
  `#[Computed]` caching, lazy-load heavy components (`lazy` attribute), and avoid large public
  properties (they are serialized on every round trip).
- Inertia: lazy/deferred props for expensive data; avoid sharing large data in `share()`.

## High-concurrency bottlenecks

| Bottleneck | Signal | Mitigation |
|---|---|---|
| DB connections | `Too many connections`, connection wait | Fewer idle workers, connection pooling (ProxySQL, PgBouncer in transaction mode with care), read replicas |
| Hot rows / locks | Lock wait timeouts, deadlocks | Shorter transactions, consistent lock order, sharded counters, queues |
| Session locking | Parallel requests from one user serialize | Laravel does not lock sessions by default; `->block()` on routes enables it deliberately. File sessions on slow disks serialize I/O |
| Cache stampede | DB spike on key expiry | `Cache::flexible`, locks, TTL jitter |
| Single Redis | Redis CPU at 100%, latency | Separate instances for cache vs queues, avoid big keys / `KEYS`, pipeline |
| External APIs | Workers blocked waiting | Timeouts (`Http::timeout()`/`connectTimeout()`), circuit-breaking via `ThrottlesExceptions`, queues |
| Rate limiter storage | Limiter on `database` cache under load | Use Redis for the cache store backing limiters |
| Uploads through PHP | Workers busy streaming bodies | Direct-to-S3 uploads with presigned URLs |

Load-test only systems you own (local/staging) and change one variable at a time.
