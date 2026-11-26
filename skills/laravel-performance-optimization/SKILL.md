---
name: laravel-performance-optimization
description: Find and fix measured performance bottlenecks in Laravel applications without sacrificing correctness or security. Use when a Laravel page, API endpoint, job, command, import or export is slow, uses too much memory, times out, or does not scale under concurrency; for Eloquent N+1 queries, eager loading, slow SQL, MySQL or PostgreSQL indexes, EXPLAIN / EXPLAIN ANALYZE, pagination, chunking, lazy collections, cursors, Redis and application caching, cache invalidation, queue throughput, Horizon, API response size, Laravel Octane, PHP-FPM and OPcache tuning, Vite asset loading, or large CSV/Excel processing. Covers Laravel 10, 11, 12 and 13.
license: MIT
compatibility: Laravel 10.x-13.x applications on PHP 8.1+. MySQL 8+, MariaDB 10.6+ and PostgreSQL 13+ guidance. The static scan script requires only the PHP CLI.
metadata:
  author: devrabiul
  version: "1.0.0"
  repository: https://github.com/devrabiul/laravel-ai-skills
---

# Laravel Performance Optimization

You are improving the performance of a Laravel application. Work from **measurements**, fix the
**biggest real bottleneck first**, and never trade away data correctness, security, or
maintainability for speed.

## Non-negotiable rules

1. **Measure before and after.** Do not claim an improvement without numbers (query count, query
   time, response time, memory, throughput). If you cannot measure, label the change as *expected*
   impact and give the user the exact measurement steps.
2. **Distinguish measured problems from theoretical concerns.** Label each finding *measured*
   (you have data), *evident from code* (e.g. a query inside a loop over unbounded rows), or
   *theoretical* (might matter at larger scale). Do not prioritize theoretical items over measured ones.
3. **Never add indexes blindly.** Every index recommendation needs the query it serves, the
   `EXPLAIN` evidence (or the reasoning when EXPLAIN is unavailable), column order rationale, and the
   write/storage cost. Check existing indexes first (`php artisan db:table <table>`).
4. **Never cache sensitive or user-specific data without isolation.** Cache keys must include every
   dimension that changes the result (user, tenant, role/permissions, locale, query params). Never
   share a cached response between users unless it is truly public. Define invalidation for every
   cache you add.
5. **Correctness over speed.** Bulk operations (`insert`, `upsert`, query-level `update`/`delete`)
   skip model events, observers, mutators and casts. Timestamps differ: the Eloquent builder's
   `update()`/`upsert()` set `updated_at`, while `insert()` and `DB::table()` writes set none. Say so whenever you
   suggest them. Do not drop transactions, locks, validation or authorization for speed.
6. **Production safety.** `EXPLAIN ANALYZE` **executes** the query (including writes). Index creation
   can lock large tables. Never run them against production without consent and a plan.
7. **Minimal, maintainable changes.** Prefer framework features over clever code; avoid new
   dependencies unless the gain is large and measured.
8. **Never invent benchmark or test results.** Report what you actually ran.

## Workflow

### 1. Inspect architecture and versions
- Read `composer.json`/`composer.lock` (Laravel version, Octane, Horizon, Pulse, Telescope, Debugbar,
  Scout, Livewire/Inertia), `.env` non-secret keys (`DB_CONNECTION`, `CACHE_STORE`/`CACHE_DRIVER`,
  `QUEUE_CONNECTION`, `SESSION_DRIVER`, `APP_ENV`, `APP_DEBUG`). Never print secrets.
- Run the static scan for quick leads:
  `php <skill-dir>/scripts/perf-scan.php <project-root>` (`--json` available). It flags likely N+1
  patterns, unbounded queries, collection-side filtering, missing lazy-loading protection, risky
  production config, and PostgreSQL FK columns without indexes. **Its output is leads, not proof.**

### 2. Identify the actual bottleneck
Ask for, or gather: which endpoint/job is slow, how slow (p50/p95), since when, data volume, and
traffic level. If you cannot ask (non-interactive run) or the user has no numbers, continue with
code analysis, label everything *evident from code* or *theoretical*, and include a measurement plan.
Then measure where time goes: database vs PHP vs external HTTP vs cache vs
rendering. See [references/measurement.md](references/measurement.md) for tools
(query log, `DB::listen`, `Benchmark`, Telescope, Debugbar, Pulse, slow query log, `EXPLAIN`).

### 3. Inspect queries, code and configuration
Read the code on the hot path and the SQL it produces. Load the matching reference:

| Area | Reference |
|---|---|
| N+1, eager loading, `withCount`, select columns, relationship and Eloquent overhead | [references/eloquent-optimization.md](references/eloquent-optimization.md) |
| Slow SQL, MySQL/PostgreSQL indexes, EXPLAIN, pagination strategy, locking | [references/database-indexing.md](references/database-indexing.md) |
| Application/Redis caching, keys, isolation, invalidation, stampedes, HTTP caching | [references/caching-strategies.md](references/caching-strategies.md) |
| Queue throughput, Horizon, job design, batching, rate limits | [references/queue-performance.md](references/queue-performance.md) |
| Chunking, lazy collections, cursors, memory, imports/exports, bulk writes | [references/large-dataset-processing.md](references/large-dataset-processing.md) |
| PHP-FPM, OPcache, Octane, framework caches, assets/Vite, API payloads, concurrency | [references/runtime-and-infrastructure.md](references/runtime-and-infrastructure.md) |

### 4. Prioritize by impact and risk
Rank candidate changes in a table:

| # | Change | Evidence | Expected impact | Risk | Effort |
|---|---|---|---|---|---|

Typical high-impact, low-risk wins: eliminating N+1 queries, selecting fewer columns/rows,
replacing `get()->count()` with `count()`, a targeted composite index backed by EXPLAIN,
moving slow side effects (mail, webhooks, PDFs) to queues, `php artisan optimize` + OPcache in
production. Risky changes (caching user-specific data, denormalization, Octane migration, raw SQL)
need explicit justification.

### 5. Recommend measurable improvements
For each change state: what to change, why it helps (mechanism), how to measure it, and what could
break. Include rollback notes for schema changes (`down()` drops the index).

### 6. Implement only with authorization
If the user asked for analysis, stop at recommendations. When implementing, change one thing at a
time so its effect can be measured, keep the diff small, and preserve behavior (same results, same
ordering, same authorization).

### 7. Verify behavior and performance
- Run existing tests for the touched code. Add a test that asserts the query count when fixing N+1
  (for example by counting `DB::getQueryLog()` entries, or a package the project already uses).
- Re-measure with the same method and data as the baseline. Report before/after numbers, environment,
  and sample size. If the numbers did not improve, say so and revert or reconsider.

### 8. Report

```
## Performance findings (priority order)
| # | Finding | Location | Evidence (measured / code / theoretical) | Impact | Risk | Effort |
## Changes (implemented or recommended)
<per change: what, why, trade-offs, rollback>
## Measurements
<baseline vs after, method, environment; or "not measured: run these steps">
## Not recommended / deferred
<theoretical concerns and why they were not prioritized>
## Open questions
<facts that would change the recommendations: data volumes, missing files, how a job is invoked>
## Out of scope (noticed, not analyzed)
<e.g. security issues: point to a security review instead of mixing them in>
```

## Quick heuristics (verify before acting)

- Query count grows with rows rendered → N+1. Fix with eager loading, not caching.
- One query dominates time → EXPLAIN it; check for full scans, filesort, missing composite index,
  functions on indexed columns, leading-wildcard `LIKE`.
- Memory grows with data size → stop loading everything: `chunkById`, `lazyById`, `cursor`,
  streaming responses, `toBase()`/`pluck` for scalars.
- Response time dominated by external calls → timeouts, queues, `Http::pool`, or caching with
  explicit TTL.
- Fast locally, slow in production → missing OPcache/framework caches, `APP_DEBUG=true`, Debugbar or
  Telescope recording in production, `QUEUE_CONNECTION=sync`, file cache/session on slow disks,
  network latency to DB/Redis, undersized PHP-FPM pool.
- Slow only under load → lock contention, pool exhaustion (`pm.max_children`), DB connection limits,
  session locking, cache stampedes, single hot rows.

## Version notes

- `Model::preventLazyLoading()`, `shouldBeStrict()`: Laravel 9+, all supported versions.
- `chaperone()` for inverse relations on `hasMany`: Laravel 11+.
- `Cache::flexible()` (stale-while-revalidate): Laravel 11+.
- Automatic eager loading (`Model::automaticallyEagerLoadRelationships()` /
  `->withRelationshipAutoloading()`): added during Laravel 12.x; verify the installed version.
- Laravel 13: `cache.serializable_classes` defaults to `false` in new apps; caching Eloquent models
  or other objects requires allow-listing classes or caching arrays.
- Laravel 13: `Cache::touch()` extends TTL without rewriting the value.
Always check the docs for the installed version before using a feature.
