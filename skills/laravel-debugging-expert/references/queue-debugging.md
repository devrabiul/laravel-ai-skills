# Queues, Failed Jobs, Scheduler, Redis and Cache Debugging

Official docs (swap the version segment to match the app):
- Queues: https://laravel.com/docs/12.x/queues
- Horizon: https://laravel.com/docs/12.x/horizon
- Scheduling: https://laravel.com/docs/12.x/scheduling
- Redis: https://laravel.com/docs/12.x/redis
- Cache: https://laravel.com/docs/12.x/cache

## Jobs are not processed

Check in this order:

1. **Which connection?** `QUEUE_CONNECTION` (`php artisan config:show queue` on 10.x+).
   - `sync` runs jobs inline during the request: no worker needed, but no async either.
   - `database` (Laravel 11+ default) needs the `jobs` table (11+ skeleton migration
     `0001_01_01_000002_create_jobs_table.php`; on 10 create it with `php artisan queue:table`).
   - `redis` needs a reachable Redis and the right `REDIS_QUEUE_CONNECTION`/queue name.
2. **Is a worker running?** `ps aux | grep -E "queue:work|horizon"`, Supervisor
   (`supervisorctl status`), systemd, or the platform's worker process.
3. **Is it listening to the right queue?** Jobs dispatched with `->onQueue('emails')` are ignored by
   a worker started without `--queue=emails` (or `--queue=high,default,emails`). The connection
   name must also match (`->onConnection('redis')`).
4. **Was the worker restarted after deploy?** Workers are long-lived and keep old code in memory.
   Run `php artisan queue:restart` (graceful) or `php artisan horizon:terminate` during deploy.
   `queue:restart` stores a signal in the **cache**: if the cache store differs between the
   deploying process and the worker, or the cache is `array`, the signal is never seen.
5. **Delayed jobs?** `->delay()`, `release($seconds)`, or `retryUntil()`.
6. **Dispatched inside a DB transaction?** The job may run before commit and fail to find the model,
   or never be dispatched if the transaction rolled back (see `after_commit`).

## Failed jobs

- `php artisan queue:failed` lists failures (UUID, connection, queue, class, exception).
- Failure storage: `failed_jobs` table (`queue.failed.driver`, usually `database-uuids`).
  Create it on 10 with `php artisan queue:failed-table`; 11+ skeleton includes it.
- Read the stored exception before retrying. `php artisan queue:retry <uuid>` re-runs one job;
  `queue:retry all` re-runs **every** failed job, which repeats side effects. Ask first.
- `queue:forget <uuid>` / `queue:flush` delete failure records permanently. `queue:prune-failed`
  deletes old records (`--hours=`).

| Error | Meaning |
|---|---|
| `... has been attempted too many times` / `MaxAttemptsExceededException` | Job exceeded `$tries`, often because it **timed out** and was re-reserved, not because the code threw |
| `... has timed out` / `TimeoutExceededException` | Ran longer than `--timeout` / `$timeout`. Requires the `pcntl` extension to enforce |
| `ModelNotFoundException` in a job | `SerializesModels` re-fetches the model by ID; it was deleted (set `public $deleteWhenMissingModels = true;` if that is acceptable) or not committed yet |
| `Serialization of 'Closure' is not allowed` | A closure, PDO, or resource stored on a job property |
| `Illuminate\Queue\InvalidPayloadException` | Payload could not be JSON-encoded (invalid UTF-8, resources) |

### `retry_after` vs `--timeout`
`retry_after` (in `config/queue.php`, per connection) is how long a reserved job may run before the
queue hands it to another worker. `--timeout` (or `$timeout`) is when the worker kills the job.
**`--timeout` must be several seconds shorter than `retry_after`**, otherwise long jobs run twice
concurrently. Supervisor's `stopwaitsecs` should exceed your longest job so deploy restarts do not
kill jobs mid-run.

### Memory and long-running workers
- Workers leak memory over time when code accumulates state (static arrays, large collections,
  query log enabled). Use `--max-jobs`, `--max-time`, `--memory` so the supervisor restarts them.
- `queue:listen` boots the framework per job (slow, picks up code changes). `queue:work` is the
  production choice.
- Static/singleton state carried between jobs causes cross-job bugs (e.g. tenant ID, locale,
  authenticated user). Reset state per job.

### Uniqueness and overlap
- `ShouldBeUnique` uses a cache lock: the cache driver must support atomic locks (`redis`,
  `database`, `memcached`, `dynamodb`, `file`, `array`). A lock left by a crashed job blocks new
  dispatches until `$uniqueFor` expires.
- `WithoutOverlapping` job middleware: also lock-based; `->expireAfter()` prevents permanent locks.

### Batches and chains
- Batches need the `job_batches` table (`php artisan queue:batches-table` on 10; included in the 11+
  skeleton). Jobs must use the `Batchable` trait.
- A failing job in a chain stops the remaining chain; `->catch()` handles it.

## Horizon

- Dashboard at `/horizon`; access in non-local environments is controlled by the `viewHorizon` gate
  in `HorizonServiceProvider`.
- Horizon only runs on the `redis` queue driver. `php artisan horizon:status`,
  `horizon:terminate` (graceful restart after deploy), `horizon:pause`/`continue`.
- Jobs stuck in "pending": supervisor config in `config/horizon.php` does not include that queue name,
  or the environment key (`'environments' => ['production' => ...]`) does not match `APP_ENV`.

## Scheduler

- Laravel 11+: tasks defined in `routes/console.php` (`Schedule::command(...)`) or via
  `->withSchedule()` in `bootstrap/app.php`. Laravel 10: `app/Console/Kernel.php::schedule()`.
- Requires a cron entry: `* * * * * cd /path && php artisan schedule:run >> /dev/null 2>&1`
  (or `php artisan schedule:work` locally).
- `php artisan schedule:list` shows next run times; `schedule:test` runs one task interactively.
- `->withoutOverlapping()` and `->onOneServer()` use cache locks: `onOneServer` requires a shared
  cache (`redis`, `database`, `memcached`, `dynamodb`). Stale locks block runs until expiry.
- Cron runs with a different user, `PATH`, and PHP binary than your shell: use absolute paths and
  check file ownership of logs it creates (root-owned `laravel.log` breaks web requests).
- Timezone: `->timezone()` or the app timezone. DST changes can skip or repeat runs.

## Redis

| Error | Cause |
|---|---|
| `Connection refused [tcp://127.0.0.1:6379]` | Redis down, wrong `REDIS_HOST`/port, Docker networking |
| `Class "Redis" not found` | `REDIS_CLIENT=phpredis` (default) but the `redis` PHP extension is missing; install it or use `predis/predis` with `REDIS_CLIENT=predis` |
| `NOAUTH Authentication required` / `WRONGPASS` | `REDIS_PASSWORD` / `REDIS_USERNAME` (ACL) missing or wrong |
| `READONLY You can't write against a read only replica` | Connected to a replica after failover |
| `OOM command not allowed` | Redis `maxmemory` reached with a `noeviction` policy |
| `MOVED` / `CROSSSLOT` | Redis Cluster without `cluster` config, or multi-key ops across slots |

- Separate Redis databases or connections for `default` (queues/sessions) and `cache`
  (`REDIS_CACHE_DB`). If cache and queue/session share one DB, `cache:clear` wipes them all.
- Prefixes: `REDIS_PREFIX` / `CACHE_PREFIX` differ between apps sharing a Redis instance. Laravel 13
  changed default prefix formats; set them explicitly when upgrading to keep existing keys.

## Cache

- Driver env name: `CACHE_DRIVER` (10) → `CACHE_STORE` (11+). An upgraded app may still read the old
  name in its published `config/cache.php`. Check the config file, not just `.env`.
- `database` cache (11+ default) needs the `cache` and `cache_locks` tables.
- Stale data: invalidation missing on write paths; cache key not including all inputs (user, tenant,
  locale, page); `rememberForever` with no invalidation.
- `file` cache with multiple servers → each server has its own cache (inconsistent reads, locks do
  not work across servers).
- Laravel 13: `cache.serializable_classes` defaults to `false` in new skeletons; objects stored in
  cache come back as `__PHP_Incomplete_Class` unless their classes are allow-listed. Store arrays, or
  list the classes explicitly.
- `php artisan cache:clear` flushes the store (see Redis note above). To remove one key use
  `Cache::forget('key')` in tinker after confirming the key name.
- Do not confuse the application cache with framework caches: `config:clear`, `route:clear`,
  `view:clear` and `event:clear` only delete files in `bootstrap/cache` and
  `storage/framework/views`; they are safe and regenerate automatically.
  **`optimize:clear` also runs `cache:clear`**, so it flushes the application cache store too.
  Prefer the individual `*:clear` commands when you only need to drop compiled files.
