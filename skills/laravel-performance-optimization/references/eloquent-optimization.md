# Eloquent Optimization

Official docs (swap the version segment to match the app):
- Eager loading: https://laravel.com/docs/12.x/eloquent-relationships#eager-loading
- Aggregates: https://laravel.com/docs/12.x/eloquent-relationships#aggregating-related-models
- Preventing lazy loading: https://laravel.com/docs/12.x/eloquent-relationships#preventing-lazy-loading
- Query builder: https://laravel.com/docs/12.x/queries

## N+1 queries

Pattern: one query for the parent list, then one query per row for a relation.

```php
// N+1: 1 query for posts + 1 per post for author + 1 per post for comments count
$posts = Post::latest()->paginate(20);
@foreach ($posts as $post) {{ $post->author->name }} ({{ $post->comments->count() }}) @endforeach
```

Fix:

```php
$posts = Post::with('author:id,name')      // select only needed columns; include the key
    ->withCount('comments')                 // aggregate in SQL, exposes comments_count
    ->latest()
    ->paginate(20);
// view: {{ $post->author->name }} ({{ $post->comments_count }})
```

Detection:
- `Model::preventLazyLoading(! app()->isProduction());` in `AppServiceProvider::boot()` throws
  `LazyLoadingViolationException` locally and in tests. `Model::shouldBeStrict()` also enables
  `preventSilentlyDiscardingAttributes` and `preventAccessingMissingAttributes`.
- In production, `Model::handleLazyLoadingViolationUsing(fn ($model, $relation) => logger()->warning(...))`
  reports without breaking pages (only when lazy loading prevention is enabled there).
- Query count per request (see measurement.md).

Where N+1 hides:
- Blade loops, API Resources (`$this->author->name` inside `toArray`), Livewire `render()`.
- Accessors and `$appends` that touch relations (`getFullAddressAttribute` reading `$this->country`).
- Policies called per row (`@can('update', $post)` where the policy loads relations).
- Model events/observers that query per saved row in imports.
- `$touches`, and `toArray()` serialization of nested relations.

Eager-loading tools:
- `with('a', 'b.c')`, constrained eager loads `with(['comments' => fn ($q) => $q->latest()->limit(5)])`
  (per-parent limits in eager loads are supported in Laravel 11+; on 10 a `limit` applies to the whole
  eager query, not per parent).
- `load()` / `loadMissing()` on already-retrieved models/collections.
- `withCount`, `withSum`, `withAvg`, `withMin`, `withMax`, `withExists`: aggregates in SQL.
- `loadCount()` etc. on collections.
- `withWhereHas('rel', fn ...)`: filter by and eager load the same constrained relation.
- `chaperone()` (Laravel 11+) on `hasMany` to hydrate the inverse `belongsTo` without extra queries
  (`$post->comments` each knowing `$comment->post`).
- Automatic eager loading (added during 12.x): `Model::automaticallyEagerLoadRelationships()` globally
  or `$collection->withRelationshipAutoloading()`. Convenient, but explicit `with()` keeps intent clear
  and is version-independent.
- `morphWith` / `MorphTo::morphWith()` for polymorphic relations.
- **Latest/oldest child per parent** (a very common N+1): define a `hasOne` with `latestOfMany()` /
  `oldestOfMany()` / `ofMany('column', 'max')` and eager load it, instead of
  `$post->comments()->latest()->first()` per row:
  ```php
  public function latestComment(): HasOne { return $this->hasOne(Comment::class)->latestOfMany(); }
  Post::with('latestComment')->withCount('comments')->paginate(20);
  ```
- **Model `$with` multiplies cost**: every query on that model (including `all()`, `get()`, `chunk()`,
  exports) also runs the eager-load queries. Remove unneeded defaults per query with `without('rel')`
  or move them to explicit `with()` calls.

## Load less data

| Instead of | Use | Why |
|---|---|---|
| `Model::all()` on big tables | Pagination, `chunkById`, or a scoped query | Loads every row and hydrates every model |
| `->get()->count()` | `->count()` | SQL `COUNT(*)` instead of hydrating rows |
| `->get()->isEmpty()` / `count() > 0` | `->exists()` / `->doesntExist()` | Stops at the first row |
| `->get()->where('status', 'paid')` | `->where('status', 'paid')->get()` | Filter in SQL, use indexes |
| `->get()->sortBy(...)->take(10)` | `->orderBy(...)->limit(10)->get()` | Database sorts/limits |
| `->get()->pluck('email')` | `->pluck('email')` | Only one column, no models |
| `->get()->sum('total')` | `->sum('total')` | Aggregate in SQL |
| `select *` with wide `TEXT`/`JSON` columns | `->select(['id', 'title', ...])` | Less I/O and memory; keep keys needed by relations |
| `->first()` inside a loop for lookup | `->whereIn(...)->get()->keyBy('id')` once | 1 query instead of N |
| Hydrating models for read-only reports | `->toBase()` or `DB::table()` | Skips model hydration, casts, accessors (also skips them for output) |

## Writes

- `$model->save()` in a loop of thousands → batch `insert()`/`upsert()` in chunks (500–1000 rows),
  noting they bypass model events, casts, mutators and timestamps (`upsert` sets timestamps when the
  model uses them via the Eloquent builder; verify for your version).
- `increment()`/`decrement()` update in one query and avoid read-modify-write races.
- `Model::withoutEvents()` / `saveQuietly()` speed up writes **only** if skipping observers is correct.
- `updateOrCreate` in a loop = 2 queries per row; prefer `upsert()` with a unique index.
- Touching (`$touches`) parents on every child save can cause write amplification.

## Relationship-specific tips

- `whereHas` generates `EXISTS` subqueries that can be slow on large tables without indexes on the
  foreign key and filtered columns. Sometimes a `whereIn` with a subquery or a join is faster: check
  EXPLAIN.
- `has('comments', '>=', 3)` uses a correlated count; consider a counter column for hot paths
  (maintained transactionally, with correctness trade-offs).
- `hasManyThrough` / nested `whereHas` can produce heavy joins; inspect generated SQL with
  `->toRawSql()`.
- Ordering by a relation column requires a join or subquery select
  (`->orderBy(User::select('name')->whereColumn('users.id', 'posts.user_id'))`).

## Serialization and API Resources

- API resources: use `whenLoaded('relation')` and `whenCounted('relation')` so resources do not
  trigger lazy loads.
- Avoid `$appends` with expensive accessors on models that are serialized in lists.
- Large JSON responses: paginate; return only fields the client uses.
