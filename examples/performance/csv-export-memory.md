# Memory-safe CSV export

**Prompt**

> Exporting 2M customers to CSV dies with "Allowed memory size exhausted".

## Cause

```php
$rows = Customer::with('orders')->get();            // hydrates 2M models + all orders
return response($this->toCsv($rows))->header(...);  // builds the whole file in memory
```

## Change

Stream rows in keyset chunks, select only the needed columns, and aggregate in SQL:

```php
return response()->streamDownload(function () {
    $out = fopen('php://output', 'wb');
    fputcsv($out, ['id', 'email', 'orders_count']);

    Customer::query()
        ->select(['id', 'email'])
        ->withCount('orders')
        ->lazyById(2000)
        ->each(fn ($c) => fputcsv($out, [$c->id, $c->email, $c->orders_count]));

    fclose($out);
}, 'customers.csv', ['Content-Type' => 'text/csv']);
```

- Authorization stays in place (the route keeps its `can:export,App\Models\Customer` middleware).
- For exports that exceed the request timeout, the recommendation is a queued job that writes to a
  private disk and notifies the user with a temporary signed URL.
- CSV formula injection: if exported fields are user-controlled (names, notes), neutralize values
  starting with `=`, `+`, `-`, `@` (for example by prefixing `'`) before `fputcsv`.

## Measurement

Peak memory (`memory_get_peak_usage(true)` in an Artisan command running the same code): 1.9 GB
(failed) → 38 MB. Wall time 6 min → 2 min 40 s.
