# Queue and Background Processing Performance

Official docs (swap the version segment to match the app):
- Queues: https://laravel.com/docs/12.x/queues
- Job middleware (rate limiting, overlap, throttling exceptions): https://laravel.com/docs/12.x/queues#job-middleware
- Batching: https://laravel.com/docs/12.x/queues#job-batching
- Horizon: https://laravel.com/docs/12.x/horizon
- Concurrency facade (Laravel 11+): https://laravel.com/docs/12.x/concurrency
- HTTP client pooling: https://laravel.com/docs/12.x/http-client#concurrent-requests

## Move slow work out of the request

Candidates: sending mail/notifications, webhooks, PDF/image generation, third-party API calls,
search indexing, report generation. Use `ShouldQueue` on jobs, listeners, mailables and notifications.
Trade-off: the user no longer gets immediate failure feedback. Design status reporting
(database status column, notifications, broadcasting) where needed.

`dispatch()->afterResponse()` / `defer()` (Laravel 11+) run work after the response is sent within
the same PHP-FPM worker: simpler than a queue, but it still occupies the worker and has no retries.

## Throughput diagnosis

Measure: jobs/minute, wait time (queued → started), runtime per job class, failure/retry rate, worker
CPU/memory. Horizon's dashboard and metrics, Pulse's slow jobs card, or `queue:monitor` give these.

| Symptom | Likely cause / fix |
|---|---|
| Wait time high, workers idle | Workers not listening to that queue name/connection |
| Wait time high, workers busy | Too few workers for load, or jobs too slow: scale processes or optimize the job |
| Runtime grows over worker lifetime | Memory/state leak: `--max-jobs`, `--max-time`, reset static state |
| Many retries | Downstream rate limits or timeouts; use `RateLimited`/`ThrottlesExceptions` middleware and backoff |
| Duplicate executions | `--timeout` ≥ `retry_after`; job not idempotent |
| DB queue slow under load | `database` driver polling and row locking; move to Redis (or SQS) at higher volume |

## Worker configuration

- `php artisan queue:work redis --queue=high,default,low --tries=3 --backoff=10 --timeout=60 --max-jobs=1000 --max-time=3600`
- Queue priority is strict order: a busy `high` queue starves `low`. Dedicated workers per queue
  avoid starvation.
- `--sleep` controls polling interval when empty; Redis `block_for` (connection config) lets the
  worker block on the list instead of polling.
- Horizon: `balance` strategies `auto` (scales processes per queue by workload, bounded by
  `minProcesses`/`maxProcesses`), `simple`, or `false`; `autoScalingStrategy` `time` or `size`.
- Each worker process holds a DB connection: workers × servers must fit within DB `max_connections`.
- Memory per worker × processes must fit in RAM alongside PHP-FPM.

## Job design

- **Small payloads**: `SerializesModels` stores model identifiers, re-fetching on handle (fresh data,
  one query). Do not pass large arrays/collections in the payload; pass IDs.
- **Idempotency**: jobs can run more than once (retries, timeouts). Use unique constraints,
  status checks, or `ShouldBeUnique` / `ShouldBeUniqueUntilProcessing`.
- **Fan-out**: split a huge job into a batch of chunked jobs (`Bus::batch([...])->dispatch()`), each
  processing N IDs, rather than one job iterating millions of rows.
- **Chains** run sequentially; use them for ordering, not throughput.
- **External APIs**: `Http::pool()` for concurrent requests within a job; job middleware
  `RateLimited` (Redis-backed `RateLimitedWithRedis` available) to respect provider limits;
  `ThrottlesExceptions` to back off when the provider is failing.
- **Overlap**: `WithoutOverlapping($key)` for per-resource serialization; set `expireAfter`.
- **Transactions**: dispatch after commit to avoid workers reading uncommitted data
  (`->afterCommit()` or connection `after_commit`).
- **Timeouts**: set `$timeout` per job class from measured runtime; keep below `retry_after`.
- **Failures**: `failed()` method for cleanup/notification; `$tries` or `retryUntil()`; `$backoff`
  as array for exponential backoff.

## Concurrency inside a request

- `Concurrency::run([fn () => ..., fn () => ...])` (Laravel 11+) runs closures in parallel child
  processes (default `process` driver) or via `fork` (CLI only). Each closure is serialized; process
  start-up overhead means it only pays off for slow, independent work.
- `Http::pool()` for parallel HTTP without extra processes.

## Scheduler performance

- Long-running scheduled commands: `->runInBackground()` so they do not delay other tasks;
  `->withoutOverlapping()` to prevent pile-ups; `->onOneServer()` with a shared cache in
  multi-server setups.
- Heavy scheduled commands should dispatch jobs instead of doing all work inline.
