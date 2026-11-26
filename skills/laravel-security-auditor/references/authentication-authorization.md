# Authentication and Authorization Review

Official docs (swap the version segment to match the app):
- Authentication: https://laravel.com/docs/12.x/authentication
- Authorization (Gates, Policies): https://laravel.com/docs/12.x/authorization
- Route model binding: https://laravel.com/docs/12.x/routing#route-model-binding
- Hashing: https://laravel.com/docs/12.x/hashing
- Password validation: https://laravel.com/docs/12.x/validation#validating-passwords
- Email verification: https://laravel.com/docs/12.x/verification
- OWASP Authentication Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
- OWASP Authorization Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html

## Route inventory

Build a table of every route: method, URI, middleware, controller action, parameters.
`php artisan route:list -v --except-vendor` (if the app boots), otherwise read `routes/*.php`,
`bootstrap/app.php` (11+) or `RouteServiceProvider` (10) for prefixes and groups.

Flag:
- State-changing routes (`POST`/`PUT`/`PATCH`/`DELETE`, or GET routes that change state) without
  `auth` (or `auth:sanctum`, etc.).
- Admin/staff areas protected only by `auth` (any logged-in user) without a role/permission check.
- Routes excluded from middleware with `->withoutMiddleware(...)`.
- Debug/test routes left in production (`/phpinfo`, `/test`, `/debug`, seed endpoints).
- Signed routes (`signed` middleware) used for sensitive actions without expiry
  (`URL::temporarySignedRoute`).

## Broken access control / IDOR

The most common serious Laravel finding. Pattern:

```php
// Vulnerable: any authenticated user can read any invoice by changing the ID
public function show(int $id) {
    return Invoice::findOrFail($id);
}
```

Fixes (choose what matches the codebase):

```php
// Policy + route model binding
Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->can('view', 'invoice');

public function show(Invoice $invoice) {
    Gate::authorize('view', $invoice);   // or $this->authorize() if the controller has AuthorizesRequests
    return new InvoiceResource($invoice);
}

// Or scope the query to the owner
$invoice = $request->user()->invoices()->findOrFail($id);
```

Check:
- Every action that takes an ID (route param, query string, body field, hidden input, Livewire
  public property, Inertia form field) verifies ownership/permission **server-side**.
- Nested resources: `/teams/{team}/projects/{project}`, ensuring `project` belongs to `team` via
  `->scopeBindings()` **and** that the user belongs to `team`.
- Bulk endpoints: `whereIn('id', $request->ids)` must also be scoped.
- Related-ID fields in forms: `project_id` submitted by the user must be validated as belonging to
  the user/tenant (`Rule::exists('projects', 'id')->where('team_id', $teamId)`), not just `exists:projects,id`.
- Download/export endpoints and signed URLs.
- UI hiding (`@can`, hidden buttons) is not enforcement.
- `Response::denyAsNotFound()` / returning 404 avoids leaking resource existence.

## Policies and Gates

- Policies are auto-discovered by naming convention (`App\Models\Post` → `App\Policies\PostPolicy`).
  Unregistered/undiscovered policies mean `Gate::authorize` throws (denied), but `@can` silently
  hides; neither grants access, so look for **missing calls**, not missing policies.
- `Gate::before()` returning `true` for admins: check how "admin" is determined (a mass-assignable
  `is_admin` column is a privilege-escalation chain).
- `before()` returning `null` vs `false`: `false` denies everything, `null` falls through.
- Policy methods with `?User $user` allow guests: confirm that is intended.
- `authorizeResource()` (controller constructor, Laravel 10 style) maps only resource methods;
  extra actions need explicit authorization.
- Policies must check **the relationship to the resource** (`$user->id === $post->user_id`,
  team membership), not just a role.
- Livewire: authorize inside **each action** method and `mount()`; public properties holding IDs must
  be `#[Locked]` or re-validated.
- Filament / Nova / admin panels: resource policies and `canAccessPanel()` (Filament) implemented.

## Authentication weaknesses

- **Session fixation**: `$request->session()->regenerate()` after login (Breeze/Fortify/Jetstream
  do this). Custom login code must do it too.
- **Logout**: `Auth::logout()` + `$request->session()->invalidate()` + `$request->session()->regenerateToken()`.
- **Password change/reset** should invalidate other sessions (`Auth::logoutOtherDevices($password)`
  with the `AuthenticateSession` middleware) and revoke API tokens where appropriate.
- **Rate limiting** on login, register, password reset, email verification resend, 2FA/OTP:
  `RateLimiter::for('login', fn (Request $r) => Limit::perMinute(5)->by(Str::lower($r->input('email')).'|'.$r->ip()))`
  and `->middleware('throttle:login')`. Breeze's `LoginRequest::ensureIsNotRateLimited()` and
  Fortify's `login` limiter provide this; custom auth often lacks it.
- **User enumeration**: different messages/timings for "unknown email" vs "wrong password", and
  password reset responses revealing account existence. Usually Low/Medium.
- **Password storage**: `Hash::make()` / the `hashed` cast (10.x+). Flag `md5`, `sha1`, `sha256`,
  unsalted or reversible (`encrypt()`) passwords as High/Critical.
- **Password policy**: `Password::min(8)` (or stronger) with `->uncompromised()` (calls the Have I
  Been Pwned range API using k-anonymity: an external request; note it).
- **Hash comparison**: `Hash::check()`; comparing tokens/signatures with `==` or `===` is not
  constant-time: use `hash_equals()`.
- **Remember me**: `remember_token` rotation happens on logout; long `remember` lifetimes increase risk.
- **Email verification**: `MustVerifyEmail` + `verified` middleware if features rely on verified emails.
- **2FA**: Fortify's 2FA requires confirmation (`confirmPassword`) settings; recovery codes stored
  encrypted.
- **Password confirmation**: `password.confirm` middleware for sensitive actions (changing email,
  deleting account, API token creation).
- **Socialite**: map by provider ID, not by unverified email from the provider (account takeover via
  email collision).
- **Impersonation features**: authorization on start, audit logging, cannot impersonate higher roles.

## Hashing configuration

- `config/hashing.php`: `bcrypt` (rounds via `BCRYPT_ROUNDS`, 12 in recent skeletons) or `argon2id`.
  Rounds below 10 → Low/Medium finding.
- Laravel 11+ rehashes passwords on login automatically when the cost changes
  (`rehash_on_login` option in `config/hashing.php`).
- `Hash::needsRehash()` for custom flows.
