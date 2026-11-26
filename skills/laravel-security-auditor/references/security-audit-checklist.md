# Laravel Security Audit Checklist

Use as a coverage checklist. Mark each item ✅ reviewed/OK, ❌ finding (with ID), ➖ not applicable,
or ⚠️ not reviewed (state why in the report's limitations).

## 0. Scope and context
- [ ] Scope confirmed (repo, branch, paths, environments); authorization to audit confirmed
- [ ] Laravel/PHP versions and support status recorded
- [ ] App type: public internet / internal; multi-tenant; handles payments, health data, PII
- [ ] Auth stack identified: Breeze / Fortify / Jetstream / starter kit / custom; Sanctum / Passport

## 1. Configuration and secrets
- [ ] `APP_DEBUG=false` and `APP_ENV=production` for production (config + deployment docs)
- [ ] No secrets committed (`.env`, keys, `auth.json`, hard-coded credentials in `config/`)
- [ ] `.env.example` contains no real values
- [ ] Logs and on-disk artifacts (`storage/logs`, exports, backups) contain no secrets/PII
- [ ] Web root is `public/`; dotfiles denied; no backups in `public/`
- [ ] Debug tools (Debugbar, Telescope, Horizon, Pulse, log viewers) disabled or gated in production
- [ ] Session cookie flags: `secure`, `http_only`, `same_site`; sensible lifetime
- [ ] Trusted proxies configured narrowly
- [ ] Security headers (HSTS, CSP, nosniff, frame-ancestors, Referrer-Policy)
- [ ] CORS: origins, credentials, anchored patterns
- [ ] Laravel 13: `cache.serializable_classes` restricted; session serialization

## 2. Authentication
- [ ] Password hashing via `Hash`/`hashed` cast; cost ≥ default
- [ ] Session regenerated on login; invalidated + token regenerated on logout
- [ ] Rate limiting on login, registration, password reset, verification resend, 2FA/OTP
- [ ] Password reset tokens expire and are single-use (config `auth.passwords.*.expire`, `throttle`)
- [ ] User enumeration (messages/timing) assessed
- [ ] Email verification enforced where required
- [ ] Password confirmation for sensitive actions
- [ ] Social login maps by provider ID; account linking safe
- [ ] 2FA secrets/recovery codes encrypted

## 3. Authorization and access control
- [ ] Route inventory built; every state-changing route authenticated
- [ ] Admin routes check role/permission, not only `auth`
- [ ] Every ID-accepting action has a policy/gate check or owner-scoped query (IDOR)
- [ ] Nested resources use `scopeBindings()` and membership checks
- [ ] `exists`/`unique` rules scoped to owner/tenant
- [ ] `Gate::before` / policy `before` logic reviewed
- [ ] Livewire actions authorize; ID-holding public properties `#[Locked]`
- [ ] Admin panels (Filament/Nova) policies and panel access
- [ ] Signed URLs have expiry; sensitive actions not reachable via GET

## 4. Input handling and injection
- [ ] No raw SQL with interpolated input; identifiers (sort/column) allow-listed
- [ ] Blade `{!! !!}` uses reviewed; URL/JS contexts handled; Markdown rendered safely
- [ ] Frontend `v-html`/`dangerouslySetInnerHTML`/`x-html` reviewed
- [ ] Mass assignment: no `$guarded = []` on sensitive models; no `$request->all()` into models; sensitive columns not fillable
- [ ] No `unserialize` on untrusted data
- [ ] No shell execution with input; `Process::run` uses array form
- [ ] No dynamic `include`, class instantiation, or `Blade::render` from input
- [ ] Open redirects
- [ ] XML parsing flags

## 5. Files
- [ ] Upload validation (type via content, size, dimensions); SVG handling
- [ ] Server-generated filenames; no client names in paths
- [ ] Sensitive files on private disks; downloads authorized
- [ ] No script execution in upload dirs; `nosniff`; attachments for active content
- [ ] Path traversal in download/view/include endpoints
- [ ] Archive extraction and image processing safety

## 6. Outbound requests and integrations
- [ ] SSRF: user-supplied URLs validated (scheme, host allow-list, private IP block, redirects)
- [ ] Webhooks verify signatures and timestamps; CSRF exclusion limited to them
- [ ] Third-party API keys not exposed to the frontend
- [ ] Timeouts on outbound HTTP

## 7. APIs
- [ ] Token auth on API routes; token expiry; abilities/scopes enforced
- [ ] Tokens revoked on password change/compromise; not passed in URLs
- [ ] API resources expose explicit fields only; `$hidden` on models
- [ ] Includes/filters/sorts allow-listed
- [ ] Rate limits; pagination caps; array size limits

## 8. Multi-tenancy (if applicable)
- [ ] Tenant resolution verified against membership
- [ ] Global scopes on all tenant models; bypasses justified
- [ ] `DB::table`/raw queries scoped
- [ ] Queue/scheduler/Octane tenant context
- [ ] Cache keys, storage paths, search indexes, broadcast channels scoped

## 9. Data protection and logging
- [ ] Sensitive columns encrypted where required
- [ ] Logs exclude passwords/tokens/PII; `dontFlash` configured
- [ ] Error responses do not leak internals
- [ ] Inertia shared props / Livewire state contain no secrets

## 10. Dependencies
- [ ] `composer audit` results recorded (advisory IDs)
- [ ] `npm audit` results recorded
- [ ] Framework and key packages within security support
- [ ] Abandoned packages noted

## 11. Business logic
- [ ] Race conditions on money/stock/coupons (locks, atomic updates, unique constraints)
- [ ] Client-supplied prices/quantities validated server-side
- [ ] Workflow steps cannot be skipped; one-time tokens cannot be replayed
