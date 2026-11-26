# Measuring Laravel Performance

No measurement, no claim. Use the lightest tool that answers the question, and measure with
realistic data volumes (a 20-row local table hides every N+1 and every missing index).

Official docs:
- Database events / query log: https://laravel.com/docs/12.x/database#listening-for-query-events
- Benchmark helper: https://laravel.com/docs/12.x/helpers#benchmarking
- Telescope: https://laravel.com/docs/12.x/telescope
- Pulse: https://laravel.com/docs/12.x/pulse
- MySQL slow query log: https://dev.mysql.com/doc/refman/8.0/en/slow-query-log.html
- PostgreSQL `pg_stat_statements`: https://www.postgresql.org/docs/current/pgstatstatements.html

## Baseline checklist

Record before changing anything:
- Endpoint/job/command, input parameters, dataset size (row counts of involved tables).
- Wall time (several runs; report median, and p95 if available), query count, total query time,
  slowest query, peak memory.
- Environment: local/staging/production, `APP_DEBUG`, OPcache on/off, Debugbar/Telescope on/off (they
  add overhead), database version, cold vs warm cache.

## Query count and time

Temporary instrumentation (remove after measuring):

```php
use Illuminate\Support\Facades\DB;

DB::enableQueryLog();
$result = app(\App\Actions\BuildDashboard::class)->handle($user);
$log = DB::getQueryLog();
logger()->debug('perf', [
    'queries' => count($log),
    'ms' => array_sum(array_column($log, 'time')),
]);
```

Per-request listener:

```php
DB::listen(fn ($q) => $q->time > 100 && logger()->warning('slow query', ['sql' => $q->sql, 'ms' => $q->time]));
```

Built-in threshold alert (Laravel 9+), e.g. in `AppServiceProvider::boot()`:

```php
DB::whenQueryingForLongerThan(500, function ($connection, $event) {
    logger()->warning("Queries took > 500ms in one request on {$connection->getName()}");
});
```

Avoid logging bindings: they can contain personal data.

## Timing PHP code

```php
use Illuminate\Support\Benchmark;

Benchmark::dd(fn () => $service->run(), iterations: 10);   // dumps average ms and stops
$ms = Benchmark::measure(fn () => $service->run());          // returns ms
```

For memory: `memory_get_peak_usage(true)` before/after (CLI commands and jobs especially).

## Tools

| Tool | Use for | Caveat |
|---|---|---|
| Laravel Debugbar (`barryvdh/laravel-debugbar`) | Local per-request queries, duplicates, timeline | Never enable in production; it adds overhead and leaks data |
| Telescope | Local/staging requests, queries, jobs, cache hits | Records a lot; overhead; gate it (`viewTelescope`) and prune storage |
| Pulse | Production-friendly aggregates: slow requests, slow queries, slow jobs, cache hit rate | Needs storage/ingest config; sampling recommended at high traffic |
| APM (New Relic, Datadog, Sentry Performance, etc.) | Production traces with spans | Third-party data sharing; use what the project already has |
| MySQL slow query log / `performance_schema` | Real slow queries in production | Requires DB admin access |
| PostgreSQL `pg_stat_statements`, `log_min_duration_statement` | Aggregated query cost | Extension must be enabled |
| `EXPLAIN` / `->explain()` | Query plans | See database-indexing.md; `ANALYZE` executes the query |
| PHP-FPM slow log | Stack traces of slow requests | Server config access |
| `ab`, `wrk`, `k6`, `hey` | Load tests | Run against local/staging only, never someone else's server |

## Reporting measurements

```
Baseline (staging, 50k orders, warm cache, 5 runs median):
  GET /orders → 1,840 ms, 213 queries (1,402 ms in DB), peak 74 MB
After eager loading + composite index:
  GET /orders → 210 ms, 4 queries (38 ms in DB), peak 22 MB
```

If you could not run measurements, write the plan instead: which command, what to record, and what
result would confirm or refute the hypothesis.
