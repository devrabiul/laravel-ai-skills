# Slow filtered query and index design

**Prompt**

> This query takes 1.8 s on a 4M-row `orders` table:
> `Order::where('tenant_id', $t)->where('status', 'paid')->orderByDesc('created_at')->limit(50)->get()`

## Protocol followed

1. **Existing indexes** (`php artisan db:table orders`): `PRIMARY(id)`, `orders_tenant_id_index(tenant_id)`.
2. **EXPLAIN** (plain, does not execute):

   | type | key | rows | Extra |
   |---|---|---|---|
   | ref | orders_tenant_id_index | 412,000 | Using where; Using filesort |

   The tenant index narrows to 412k rows, then MySQL filters by status and sorts them all.
3. **Proposal**: composite index `(tenant_id, status, created_at)`. Equality columns first, then the
   sort column, so MySQL can read the newest 50 rows in index order without a filesort.
4. **Costs**: an extra index on a write-heavy table (≈ 120 MB estimated from row size), slightly slower
   inserts. The existing `(tenant_id)` index becomes redundant (leftmost prefix) and can be dropped
   later, once evidence shows nothing else depends on it.
5. **Migration**:
   ```php
   Schema::table('orders', function (Blueprint $table) {
       $table->index(['tenant_id', 'status', 'created_at'], 'orders_tenant_status_created_idx');
   });
   // down(): $table->dropIndex('orders_tenant_status_created_idx');
   ```
   Run during low traffic. InnoDB builds it online, but metadata locks wait for long transactions.
6. **After (staging)**: EXPLAIN shows `type=ref`, `key=orders_tenant_status_created_idx`, `rows=50`,
   no filesort. Median time 1,800 ms → 4 ms.

## Not recommended

An index on `status` alone (low selectivity) or caching the query (it is per-tenant and changes
constantly) was rejected, with reasons given.
