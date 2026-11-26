# Large Datasets: Chunking, Lazy Collections, Cursors, Imports and Exports

Official docs (swap the version segment to match the app):
- Chunking results: https://laravel.com/docs/12.x/eloquent#chunking-results
- Lazy collections: https://laravel.com/docs/12.x/collections#lazy-collections
- Cursors: https://laravel.com/docs/12.x/eloquent#cursors
- Streamed responses / downloads: https://laravel.com/docs/12.x/responses#streamed-responses
- Filesystem streams: https://laravel.com/docs/12.x/filesystem
- Upserts: https://laravel.com/docs/12.x/queries#upserts
- PHP `fgetcsv`: https://www.php.net/manual/en/function.fgetcsv.php

## Choosing an iteration strategy

| Method | Queries | Memory | Eager loading | Safe when updating rows matched by the filter? |
|---|---|---|---|---|
| `get()` / `all()` | 1 | All rows hydrated | Yes | n/a |
| `chunk(1000, fn)` | 1 per chunk (OFFSET) | One chunk | Yes | **No**: rows shift, some are skipped |
| `chunkById(1000, fn)` | 1 per chunk (keyset on id) | One chunk | Yes | Yes |
| `lazy()` | 1 per chunk (OFFSET) | One chunk, streamed as LazyCollection | Yes | No |
| `lazyById()` / `lazyByIdDesc()` | 1 per chunk (keyset) | One chunk | Yes | Yes |
| `cursor()` | 1 | One model at a time (but see below) | **No** | Risky |
| `each()` / `eachById()` | wrappers around chunk / chunkById | One chunk | Yes | eachById: yes |

Notes:
- `cursor()` uses a PDO cursor. With MySQL's default **buffered** queries, the driver still loads
  the full result set into memory on the client side: the savings are model hydration only.
  Prefer `lazyById()` for very large tables.
- `cursor()` cannot eager load relations; accessing relations inside the loop causes N+1.
- When ordering matters with `chunkById`, keyset uses the primary key; custom columns can be passed
  (`chunkById(1000, fn, column: 'id')`), and the column must be unique.
- Disable the query log in long processes (`DB::disableQueryLog()`; it is off by default unless
  enabled) and avoid accumulating results in arrays.

## Memory hygiene in long-running commands/jobs

- Watch `memory_get_peak_usage(true)` per N iterations.
- Unset large variables; avoid collecting all results; write output incrementally.
- Model events/observers and Telescope recording add per-row overhead. Disable Telescope recording
  for the command if it is installed in that environment, and only skip events if that is correct.
- `--memory` / `--max-jobs` on workers to recycle processes.

## Imports (CSV and similar)

Stream the file, validate per row, write in batches, and make the import resumable/idempotent:

```php
use Illuminate\Support\LazyCollection;

LazyCollection::make(function () use ($path) {
    $handle = fopen($path, 'rb');
    try {
        $header = fgetcsv($handle);
        while (($row = fgetcsv($handle)) !== false) {
            yield array_combine($header, $row);
        }
    } finally {
        fclose($handle);
    }
})
->chunk(1000)
->each(function (LazyCollection $rows) {
    $valid = $rows->filter(fn ($r) => filter_var($r['email'] ?? null, FILTER_VALIDATE_EMAIL))
        ->map(fn ($r) => ['email' => strtolower($r['email']), 'name' => $r['name'] ?? null,
            'created_at' => now(), 'updated_at' => now()])
        ->values()->all();

    DB::transaction(fn () => Customer::upsert($valid, uniqueBy: ['email'], update: ['name', 'updated_at']));
});
```

- `upsert` needs a **unique index** on the `uniqueBy` columns (Laravel 13 throws on MySQL/MariaDB
  when `uniqueBy` is empty).
- Bulk `insert`/`upsert` skip model events, mutators, casts: apply transformations explicitly.
- Batch size: 500–1000 rows is a common starting point; MySQL's `max_allowed_packet` and PostgreSQL's
  65,535 bind-parameter limit cap rows × columns per statement.
- Large imports belong in queued jobs (chunked into a batch), with progress tracking and a report of
  rejected rows.
- Validate file type/size before processing; treat contents as untrusted (CSV formula injection
  matters for exports opened in spreadsheets: prefix cells starting with `=`, `+`, `-`, `@`).
- Third-party packages (e.g. `maatwebsite/excel`, `spatie/simple-excel`) provide chunked reading;
  use what the project already has.

## Exports

Stream instead of building the file in memory:

```php
return response()->streamDownload(function () {
    $out = fopen('php://output', 'wb');
    fputcsv($out, ['id', 'email', 'total']);
    Order::query()->select(['id', 'email', 'total'])->lazyById(2000)
        ->each(fn ($o) => fputcsv($out, [$o->id, $o->email, $o->total]));
    fclose($out);
}, 'orders.csv', ['Content-Type' => 'text/csv']);
```

- Authorization and tenant scoping still apply to exports.
- Very large exports: generate in a queued job to a private disk (`Storage::writeStream`), then
  notify with a temporary signed URL.
- Use `toBase()` (or `DB::table`) when model features are not needed.
- Output buffering or compression middleware can defeat streaming; check response is actually streamed.

## Large uploads and files

- Use `Storage::readStream()` / `writeStream()` / `putFile()` for large files instead of
  `file_get_contents`.
- For direct-to-S3 uploads, presigned URLs (`Storage::temporaryUploadUrl()` on S3, Laravel 10+)
  avoid passing large bodies through PHP.

## Filter pitfalls in batch jobs

- `where('archived', false)` does not match `NULL`. If the column is nullable, rows with `NULL` are
  never processed: use `->where(fn ($q) => $q->where('archived', false)->orWhereNull('archived'))`, or
  backfill and make the column `NOT NULL DEFAULT false`.
- A job that modifies the very column it filters on must use keyset iteration (`chunkById`/`lazyById`).
  With `chunk()` (OFFSET) roughly every other batch is skipped.
- Batch UPDATE via the builder: `Post::whereKey($ids)->update([...])` sets `updated_at` (Eloquent
  builder) but fires no model events/observers. `DB::table()->update()` sets no timestamps.

## Large deletes and updates

- `Model::where(...)->delete()` on millions of rows creates a huge transaction and long locks.
  Delete in bounded batches (`->limit(5000)` in a loop on MySQL, or `chunkById` collecting IDs) with
  short pauses if replication lag matters.
- `MassPrunable` / `Prunable` models with `php artisan model:prune` for scheduled cleanup
  (`MassPrunable` deletes in chunks without model events).
