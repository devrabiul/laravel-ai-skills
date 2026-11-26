# Slow Queries, Indexing and EXPLAIN (MySQL / MariaDB / PostgreSQL)

Official docs:
- Laravel indexes: https://laravel.com/docs/12.x/migrations#indexes
- Laravel pagination: https://laravel.com/docs/12.x/pagination
- MySQL EXPLAIN output: https://dev.mysql.com/doc/refman/8.0/en/explain-output.html
- MySQL EXPLAIN ANALYZE: https://dev.mysql.com/doc/refman/8.0/en/explain.html#explain-analyze
- MySQL multiple-column indexes: https://dev.mysql.com/doc/refman/8.0/en/multiple-column-indexes.html
- MySQL online DDL: https://dev.mysql.com/doc/refman/8.0/en/innodb-online-ddl-operations.html
- PostgreSQL EXPLAIN: https://www.postgresql.org/docs/current/using-explain.html
- PostgreSQL indexes: https://www.postgresql.org/docs/current/indexes.html
- PostgreSQL CREATE INDEX CONCURRENTLY: https://www.postgresql.org/docs/current/sql-createindex.html#SQL-CREATEINDEX-CONCURRENTLY

## Index recommendation protocol (mandatory)

1. Capture the **exact SQL** (`->toRawSql()`, query log, slow log). Note how often it runs.
2. Check **existing indexes**: `php artisan db:table <table>`, `SHOW INDEX FROM t` (MySQL),
   `\d t` (psql). An existing composite index may already cover it, or a small change to the query
   may let it be used.
3. Run **EXPLAIN** (plain EXPLAIN does not execute the query). Identify full scans, filesorts,
   temporary tables, rows examined vs rows returned.
4. Propose the index with **column order rationale**, then the expected plan.
5. State costs: slower writes on that table, extra storage, migration lock risk on large tables.
6. Verify after: EXPLAIN again plus a timing on realistic data.

Never recommend "index every foreign key / every column in WHERE" wholesale.

## Getting plans from Laravel

```php
// Laravel 8+: returns a collection of plan rows (plain EXPLAIN, does not execute)
Order::where('customer_id', 42)->where('status', 'paid')->orderByDesc('created_at')->explain()->dd();
```

`EXPLAIN ANALYZE` (MySQL 8.0.18+) and `EXPLAIN (ANALYZE, BUFFERS)` (PostgreSQL) **execute the
statement**. For `UPDATE`/`DELETE`/`INSERT` on PostgreSQL wrap in `BEGIN; ... ROLLBACK;`. Prefer a
staging copy with production-like volume. Ask before running on production.

## Reading MySQL EXPLAIN

| Column | What to look for |
|---|---|
| `type` | Best → worst: `const`, `eq_ref`, `ref`, `range`, `index` (full index scan), `ALL` (full table scan) |
| `possible_keys` / `key` | `key` NULL means no index used |
| `key_len` | How many bytes (≈ columns) of a composite index are used |
| `rows` | Estimated rows examined; compare with rows returned |
| `filtered` | % of rows remaining after conditions; low with high `rows` = poor selectivity |
| `Extra` | `Using filesort`, `Using temporary` (costly on big sets); `Using index` = covering index (good); `Using where` (filtering after reading) |

## Reading PostgreSQL EXPLAIN

- `Seq Scan` on a large table with a selective filter → index candidate. On small tables a seq scan
  is often correct.
- `Index Scan` / `Index Only Scan` (needs visibility map; `VACUUM` helps) / `Bitmap Heap Scan`.
- With `ANALYZE`: compare **estimated rows vs actual rows**; large mismatches mean stale statistics
  (`ANALYZE table`) or correlated columns.
- `Sort Method: external merge` = sort spilled to disk (`work_mem` or an index that matches `ORDER BY`).
- `Nested Loop` with a large outer side and inner seq scan → missing index on the join column.

## Composite index design

- **Equality columns first, then range/sort columns.** For
  `WHERE customer_id = ? AND status = ? ORDER BY created_at DESC` use
  `(customer_id, status, created_at)`.
- **Leftmost prefix**: `(a, b, c)` serves `a`, `a,b`, `a,b,c`, not `b` or `c` alone.
- A range condition (`>`, `BETWEEN`, `LIKE 'x%'`) stops later columns from being used for further
  index seeking (MySQL); put it last.
- Covering index: include selected columns to avoid table lookups (MySQL: add to the index;
  PostgreSQL 11+: `INCLUDE (...)` via a raw statement).
- Selectivity: a boolean/status column alone rarely helps; combined with a selective column it can.
- Laravel: `$table->index(['customer_id', 'status', 'created_at']);`. Name long indexes explicitly
  (MySQL identifier limit is 64 chars).
- PostgreSQL partial indexes (`WHERE deleted_at IS NULL`) and expression indexes need
  `DB::statement()`; they are powerful for soft deletes and case-insensitive lookups.

## Query patterns that defeat indexes

| Pattern | Better alternative |
|---|---|
| `whereDate('created_at', $d)` / `whereYear` / `whereMonth` (wrap the column in a function) | Range: `where('created_at', '>=', $start)->where('created_at', '<', $end)` |
| `LIKE '%term%'` | Full-text index (`$table->fullText()` + `whereFullText()`), Scout, or a search engine |
| `LOWER(email) = ?` | Store normalized values, a case-insensitive collation (MySQL default `_ci`), or an expression index (PostgreSQL) |
| `OR` across different columns | `UNION`, or separate indexed queries |
| Comparing different types (string column vs int binding) | Match types; implicit casts can prevent index use |
| `ORDER BY RAND()` / `inRandomOrder()` on large tables | Random ID range, precomputed sample, or app-side selection |
| Deep `OFFSET` pagination (`?page=5000`) | `cursorPaginate()` / keyset (`where id < ?` order by id) |
| `whereHas` on unindexed FK | Index the FK column (InnoDB creates FK indexes automatically; **PostgreSQL does not**) |
| `COUNT(*)` for "total pages" on huge tables | `simplePaginate()` / `cursorPaginate()` (no total count query) |

## Pagination choices

| Method | Count query | Random page access | Notes |
|---|---|---|---|
| `paginate()` | Yes | Yes | Count can be slow on big filtered sets |
| `simplePaginate()` | No | Next/prev only | Cheap; fetches `perPage + 1` rows |
| `cursorPaginate()` | No | Next/prev only | Keyset; stable under inserts; requires ordering by unique column(s) and no `OFFSET` |

## Applying indexes safely

- Indexes are created in migrations; give a `down()` that drops them.
- Large MySQL tables: InnoDB online DDL usually allows concurrent DML for `ADD INDEX`, but metadata
  locks still wait for long transactions. Schedule during low traffic; tools like `pt-online-schema-change`
  or `gh-ost` exist for very large tables.
- PostgreSQL: `CREATE INDEX CONCURRENTLY` avoids blocking writes but cannot run in a transaction. Set
  `public $withinTransaction = false;` on the migration and use `DB::statement('CREATE INDEX CONCURRENTLY ...')`.
- Remove unused/duplicate indexes only with evidence (`sys.schema_unused_indexes` in MySQL,
  `pg_stat_user_indexes.idx_scan` in PostgreSQL) and after confirming no rare job depends on them.

## Locking and contention

- `lockForUpdate()` / `sharedLock()` inside short transactions; index the lock predicate or InnoDB
  locks more rows (gap/next-key locks).
- Hot rows (a global counter) serialize writers: shard counters, use Redis `INCR` with periodic
  persistence, or queue the updates, considering consistency requirements.
- Long transactions (holding locks while calling HTTP APIs) cause lock waits: move I/O outside.
- Read replicas: `read`/`write` connection config with `sticky => true` avoids reading stale data right
  after a write in the same request.
