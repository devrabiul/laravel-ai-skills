# N+1 on an orders index page

**Prompt**

> `/admin/orders` takes ~3 s. 25 orders per page. Laravel 12, MySQL 8.

## Baseline (measured on staging with production-sized data)

Using `DB::enableQueryLog()` around the controller action (5 runs, median):

| Metric | Value |
|---|---|
| Response time | 2,950 ms |
| Queries | 127 |
| DB time | 2,410 ms |

`perf-scan.php` leads: `P013 Possible lazy load of $order->customer inside @foreach`,
`P013 ... $order->items`, `P001 Database query inside a loop` in `OrderResource`.

## Analysis

- 1 query for orders + 25 × `customer` + 25 × `items` + 25 × `items->sum('total')` + 25 × `shipments()->latest()->first()`.
- *Evident from code and measured*: query count scales with page size.

## Change

```php
$orders = Order::query()
    ->with(['customer:id,name,email', 'latestShipment'])
    ->withCount('items')
    ->withSum('items', 'total')
    ->latest()
    ->paginate(25);
```

`latestShipment` is a `hasOne(...)->latestOfMany()` relation, replacing the per-row
`shipments()->latest()->first()`. The view uses `items_count` / `items_sum_total`.

## After (same method and data)

| Metric | Before | After |
|---|---|---|
| Response time | 2,950 ms | 240 ms |
| Queries | 127 | 5 |
| DB time | 2,410 ms | 41 ms |

A feature test now asserts the page issues at most 6 queries, and
`Model::preventLazyLoading(! app()->isProduction())` was added to catch regressions locally.
