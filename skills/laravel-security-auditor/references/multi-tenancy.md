# Multi-Tenant Data Isolation

Official docs (swap the version segment):
- Global scopes: https://laravel.com/docs/12.x/eloquent#global-scopes
- Context (Laravel 11+): https://laravel.com/docs/12.x/context
- Validation `exists` / `unique` with conditions: https://laravel.com/docs/12.x/validation#rule-exists
- Broadcasting channel authorization: https://laravel.com/docs/12.x/broadcasting#authorizing-channels

Cross-tenant access is usually **Critical** (one customer reads/modifies another's data).

## Identify the tenancy model

- **Single database, tenant column** (`tenant_id`/`team_id`/`company_id`): isolation depends on every
  query being scoped. Most error-prone.
- **Database or schema per tenant** (e.g. `stancl/tenancy`, `spatie/laravel-multitenancy`): isolation
  depends on connection switching being correct in every context (HTTP, queues, scheduler, commands).
- **Hybrid**: shared tables (users, plans) plus tenant tables.

Find how the current tenant is resolved (subdomain, path, header, user's team, session) and whether
the user is verified as a member of that tenant. Resolving the tenant from a client-controlled header
or parameter without membership checks → Critical.

## Single-database checks

1. **Global scope on every tenant-owned model** (trait like `BelongsToTenant` adding
   `addGlobalScope`). List models with a tenant column and verify each has the scope.
2. **Scope bypasses**: grep `withoutGlobalScope`, `withoutGlobalScopes`, `DB::table(`, `DB::select(`,
   raw queries, `->toBase()` on unscoped builders. **Query builder (`DB::table`) does not apply
   Eloquent global scopes.** Each use needs an explicit tenant `where`.
3. **Creation**: `tenant_id` set server-side (model `creating` event or explicit assignment), never
   mass-assigned from request input.
4. **Validation**: `exists:projects,id` checks existence in *any* tenant. Use
   `Rule::exists('projects', 'id')->where('tenant_id', $tenantId)`. Same for `unique` rules
   (`Rule::unique('users')->where('tenant_id', $tenantId)`).
5. **Route model binding**: global scopes apply to implicit binding, but only if the tenant is resolved
   **before** `SubstituteBindings` runs (middleware priority). Otherwise the scope sees no tenant
   and may apply no filter or the wrong one.
6. **Relationships**: `belongsToMany` pivots and `hasManyThrough` paths can cross tenants when the
   related model is not tenant-scoped.
7. **Aggregates, reports, exports, search** (Scout indexes need tenant filters/separate indexes),
   **admin panels** (Filament/Nova resources must scope queries and policies).

## Context outside HTTP

- **Queued jobs**: the tenant must be serialized with the job and re-applied in `handle()` (or by a
  job middleware). Laravel 11+ `Context::add('tenant_id', ...)` is propagated to queued jobs
  dispatched during the request; verify the tenant scope reads it in workers.
- **Workers are long-lived**: tenant state stored in statics/singletons must be reset per job; otherwise
  job N runs with job N-1's tenant.
- **Scheduler/commands**: iterate tenants explicitly; no implicit "current tenant".
- **Octane**: reset tenant state per request.
- **Events/broadcasting**: private channel authorization in `routes/channels.php` must check tenant
  membership, not just authentication.
- **Notifications/mail**: links and data rendered with the right tenant context.

## Shared infrastructure

- **Cache keys** include the tenant ID (`tenant:{id}:...`); otherwise cached data leaks across tenants.
  Cache tags per tenant for invalidation.
- **Filesystem paths** prefixed by tenant; downloads check tenant ownership.
- **Sessions**: switching tenant via subdomain must not reuse sessions across tenants unintentionally
  (`SESSION_DOMAIN` scope).
- **Rate limiters**: key by tenant + user where relevant.
- **Logs**: avoid mixing tenant PII in shared log streams without access controls.

## Verification

Write feature tests with two tenants: user of tenant A requests tenant B's resources by ID through
every endpoint type (show, update, delete, export, nested routes, Livewire actions, API) and expects
403/404; jobs dispatched for tenant A only touch tenant A rows.
