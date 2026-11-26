# Database, Eloquent and Migration Debugging

Official docs (swap the version segment to match the app):
- Database: https://laravel.com/docs/12.x/database
- Query builder: https://laravel.com/docs/12.x/queries
- Migrations: https://laravel.com/docs/12.x/migrations
- Eloquent relationships: https://laravel.com/docs/12.x/eloquent-relationships
- MySQL error reference: https://dev.mysql.com/doc/mysql-errors/8.0/en/server-error-reference.html
- PostgreSQL error codes: https://www.postgresql.org/docs/current/errcodes-appendix.html

## Safe inspection commands

- `php artisan db:show`: connection, database, version, tables (read-only).
- `php artisan db:table <table>`: columns, indexes, foreign keys.
- `php artisan model:show <Model>`: attributes, casts, relations, observers.
- `php artisan migrate:status`: which migrations ran.
- `php artisan migrate --pretend`: prints the SQL a pending migration would run, without running it.
- `php artisan config:show database` (10.x+): effective config (contains credentials; do not paste
  it verbatim; redact `password`, `url`).

To see the SQL a query produces: `->toSql()` + `->getBindings()`, or `->toRawSql()` / `->dumpRawSql()`
(added during 10.x; check availability). Log all queries temporarily:

```php
DB::listen(function (\Illuminate\Database\Events\QueryExecuted $q) {
    logger()->debug('sql', ['sql' => $q->sql, 'ms' => $q->time]); // do not log bindings if they contain personal data
});
```

Remove temporary listeners after debugging.

## Connection failures

| Error | Likely cause |
|---|---|
| `SQLSTATE[HY000] [2002] Connection refused` | DB server not running, wrong host/port, Docker service name vs `127.0.0.1`, firewall |
| `SQLSTATE[HY000] [2002] No such file or directory` | `DB_HOST=localhost` makes PHP's MySQL driver use a Unix socket; use `127.0.0.1` or set `DB_SOCKET` |
| `SQLSTATE[HY000] [1045] Access denied for user` | Wrong credentials, or user lacks host grant (`'user'@'%'` vs `'user'@'localhost'`) |
| `SQLSTATE[HY000] [1049] Unknown database` | Database not created, or wrong `DB_DATABASE` |
| `SQLSTATE[HY000] [2006] MySQL server has gone away` | Long-running worker with idle connection timed out (`wait_timeout`), packet larger than `max_allowed_packet` |
| `SQLSTATE[08006]` (PostgreSQL) | Connection failure: host, `pg_hba.conf`, SSL mode |
| `could not find driver` | PHP extension missing (`pdo_mysql`, `pdo_pgsql`, `pdo_sqlite`): check `php -m` **for the same PHP binary FPM/CLI uses** |
| `Database file at path [...] does not exist` | SQLite (Laravel 11+ default): `database/database.sqlite` missing or path is relative |

If credentials look right but connection still uses old values, check for cached config
(`bootstrap/cache/config.php`).

## Common SQLSTATE codes

| Code | Meaning | Typical Laravel cause |
|---|---|---|
| `42S02` (MySQL) / `42P01` (PgSQL) | Table not found | Migration not run on this environment, wrong connection, wrong `$table` |
| `42S22` (MySQL) / `42703` (PgSQL) | Column not found | Migration missing, typo, `select()` + accessor, relationship key name wrong |
| `42S01` / `42P07` | Table already exists | Migration partially ran earlier, or table created manually; inspect `migrations` table |
| `23000` (MySQL) | Integrity constraint (duplicate key 1062, FK 1451/1452, NOT NULL 1048) | Missing unique handling, deleting parent with children, missing value |
| `23505` / `23503` / `23502` (PgSQL) | Unique / FK / NOT NULL violation | Same as above |
| `22001` | Data too long | String longer than column length |
| `HY000` 1364 | Field doesn't have a default value | Strict mode with missing column value |
| `40001` / 1213 | Deadlock | Concurrent transactions locking rows in different orders |
| `HY000` 1205 | Lock wait timeout | Long transaction holding locks |
| `25P02` (PgSQL) | Current transaction is aborted | An earlier statement in the same transaction failed; later statements fail until rollback |
| 1071 | Specified key was too long | `utf8mb4` index on old MySQL/MariaDB; long string column indexes |

## Transactions

- `DB::transaction(fn () => ..., attempts: 3)` retries **on deadlock only**. Side effects inside the
  closure (emails, HTTP calls, dispatches) may run more than once.
- Jobs/events dispatched inside a transaction can run before the transaction commits, so the worker
  cannot find the row → `ModelNotFoundException`. Fix with `->afterCommit()` on the dispatch, the
  `ShouldHandleEventsAfterCommit` (listeners) / `ShouldDispatchAfterCommit` (events) interfaces,
  `DB::afterCommit()`, or the queue connection's `after_commit => true` option.
- Manual `DB::beginTransaction()` without `commit()`/`rollBack()` in every path leaves the
  transaction open: worse in queue workers and Octane where the connection persists.
- Nested `DB::transaction()` uses savepoints; an exception in an inner transaction still needs to be
  handled correctly by the outer one.
- PostgreSQL: after any error inside a transaction, every further statement fails with `25P02`;
  find the **first** failing query.
- Deadlocks: lock rows in a consistent order, keep transactions short, index the columns used in
  `WHERE` of `UPDATE`/`DELETE` (unindexed updates lock more rows), and use `lockForUpdate()` deliberately.

## Migrations and schema

- `migrate:status` first. A migration that failed halfway on MySQL is **not** rolled back (MySQL DDL
  auto-commits); the table may exist without a `migrations` row. Fix the state manually and carefully
  rather than running `migrate:fresh` on a shared DB.
- Foreign key errors (`errno: 150`, "Foreign key constraint is incorrectly formed"): column types
  must match exactly (`foreignId()` = `unsignedBigInteger`; `increments()` = unsigned INT), the parent
  table must exist (migration order by filename timestamp), and engines/charsets must match.
- `1071 Specified key was too long`: on MySQL < 5.7.7 / MariaDB < 10.2.2 set
  `Schema::defaultStringLength(191)` in `AppServiceProvider::boot()`, or shorten indexed columns.
- Modifying columns:
  - Laravel 10 needs `doctrine/dbal` for `->change()` and `renameColumn()` on some drivers.
  - Laravel 11+ does not use Doctrine DBAL, and `->change()` **drops modifiers you do not repeat**
    (e.g. `nullable()`, `default()`, `unsigned()`, comments). Re-state every attribute you want to keep.
- SQLite cannot drop/alter some constraints in place; Laravel recreates tables, which can lose data
  if the migration is wrong. Test on a copy.
- Squashed schema (`php artisan schema:dump`) loads `database/schema/*.sql` before running newer
  migrations; mismatched dumps cause "table already exists".
- PostgreSQL: `CREATE INDEX CONCURRENTLY` cannot run inside a transaction. Set
  `public $withinTransaction = false;` on that migration class.

## Eloquent and relationships

- `Attempt to read property on null` from `$post->author->name`: the related row does not exist
  (deleted, wrong foreign key value, soft-deleted parent, global scope filtering it out). Inspect the
  data and the FK; decide whether the relationship should be required (fix data/constraints) or
  optional (handle it explicitly in the view with intent, e.g. `withDefault()` on `belongsTo`).
- Wrong key guesses: `belongsTo` infers `<method>_id`; `hasMany` infers `<parent_model>_id`.
  Custom keys must be passed explicitly. Check with `model:show`.
- `RelationNotFoundException`: the name in `with()` must match a method returning a `Relation`.
- `select()` with eager loading must include the keys the relation needs (`id`, foreign keys), or
  relations come back empty.
- Global scopes (including `SoftDeletes` and tenant scopes) silently filter rows: try
  `->withoutGlobalScopes()` **read-only, locally** to confirm. Do not ship that as the fix.
- Accessors/mutators: Laravel 9+ uses `Attribute::make(get:, set:)`; old `getXAttribute` still works.
  An accessor that touches a relation can trigger N+1 or recursion during `toArray()`.
- Casts: `'array'`/`'json'` on a non-JSON string returns `null`; `'datetime'` on invalid dates throws.
  `'encrypted'` casts fail with "The MAC is invalid" after an `APP_KEY` change.
- Mass assignment: `MassAssignmentException` → add the attribute to `$fillable` only if users are
  allowed to set it; prefer `$request->validated()`. Silently missing attributes are discarded unless
  `Model::preventSilentlyDiscardingAttributes()` is enabled (useful in local/testing).
- `updateOrCreate`/`firstOrCreate` are not atomic without a unique index; concurrent requests create
  duplicates. `createOrFirst()` (10.x+) relies on a unique constraint.

## N+1 queries

Symptoms: slow pages, query counts growing with row count, `LazyLoadingViolationException`.

Find them:
- Enable `Model::preventLazyLoading(! app()->isProduction());` in `AppServiceProvider::boot()`
  (local/testing only) to make lazy loads throw.
- Laravel Debugbar or Telescope (local only) show duplicate queries per request.
- Count queries around a code path: `DB::enableQueryLog(); ...; count(DB::getQueryLog());`.

Fix: eager load with `with()`, `load()`, `loadMissing()`, `withCount()`/`withSum()`/`withExists()`
for aggregates. For deeper performance work, use the laravel-performance-optimization skill if
it is installed.
