# Common Vulnerabilities in Laravel Code

Map findings to OWASP Top 10 (2021): https://owasp.org/Top10/
Laravel docs (swap the version segment): https://laravel.com/docs/12.x/queries,
https://laravel.com/docs/12.x/blade, https://laravel.com/docs/12.x/csrf,
https://laravel.com/docs/12.x/eloquent#mass-assignment, https://laravel.com/docs/12.x/validation
OWASP Cheat Sheets: https://cheatsheetseries.owasp.org/

For each, verify the data flow before reporting: where does the input come from, does it reach the
sink unmodified, and is there a framework or application control on the way?

## SQL injection (A03 Injection)

Eloquent and the query builder use PDO parameter binding for **values**. Injection happens with raw
expressions and with **identifiers** (column/table names, sort direction), which cannot be bound.

Vulnerable:
```php
User::whereRaw("email = '$email'")->first();
DB::select("select * from orders where status = " . $request->status);
Post::orderBy($request->input('sort'), $request->input('dir'))->get();   // identifier injection
DB::table('users')->selectRaw("count(*) as c, {$request->group}")->get();
$q->where($request->input('column'), $value);                            // column name from input
```

Safe:
```php
User::whereRaw('email = ?', [$email])->first();
DB::select('select * from orders where status = ?', [$request->status]);

$sort = in_array($request->input('sort'), ['created_at', 'total', 'name'], true) ? $request->input('sort') : 'created_at';
$dir  = $request->input('dir') === 'asc' ? 'asc' : 'desc';
Post::orderBy($sort, $dir)->get();
```

Sinks to grep: `DB::raw`, `whereRaw`, `orWhereRaw`, `havingRaw`, `orderByRaw`, `selectRaw`,
`groupByRaw`, `fromRaw`, `DB::statement`, `DB::unprepared`, `DB::select`/`insert`/`update`/`delete`
with concatenation or interpolation, `->orderBy($input)`, `->where($input, ...)`, JSON path
selectors built from input (`'meta->'.$request->key`), `Rule::unique(...)->ignore($request->input(...))`
(the docs warn never to pass user input to `ignore()`).

Severity: unauthenticated → Critical; authenticated → High; admin-only identifiers → Medium.

## Cross-site scripting (A03 Injection)

Blade `{{ $x }}` escapes with `htmlspecialchars`. Vulnerabilities come from:
- `{!! $userContent !!}`: unescaped. Acceptable only for trusted or sanitized HTML (e.g. a vetted
  HTML purifier like `mews/purifier`/HTMLPurifier).
- **URL contexts**: `<a href="{{ $user->website }}">` is escaped but `javascript:alert(1)` still runs.
  Validate the scheme (`url` rule plus allow-listing `http`/`https`, or `Str::startsWith`).
- **JavaScript contexts**: `<script>var data = {{ $json }};</script>` or
  `var name = '{{ $name }}'`. Use `@js($value)` / `Js::from($value)` or `json_encode` with
  `JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP`.
- **Attributes without quotes**: `<div class={{ $c }}>`.
- **Markdown**: `Str::markdown($input)` allows raw HTML by default. Use
  `Str::markdown($input, ['html_input' => 'strip', 'allow_unsafe_links' => false])`.
- `new HtmlString($userInput)` and `e()` bypassed by `{!! !!}`.
- Frontend: Vue `v-html`, React `dangerouslySetInnerHTML`, Alpine `x-html`, jQuery `.html()`.
- SVG and HTML uploads served from the app's origin (see secure-file-uploads.md).
- Validation error messages or flash messages echoing raw input through `{!! !!}`.
- JSON API responses are not XSS by themselves unless served as `text/html`.

Severity: stored XSS visible to other users/admins → High; reflected → Medium; self-XSS → Low/Info.
Mitigation in depth: Content-Security-Policy (see configuration-hardening.md).

## CSRF (A01 Broken Access Control)

- Web routes are protected by the CSRF middleware by default (Laravel 10 `VerifyCsrfToken`,
  11/12 `ValidateCsrfToken`, 13 `PreventRequestForgery`).
- Findings: user-facing routes in the CSRF `except` list (Laravel 10 `$except` property; 11/12
  `validateCsrfTokens(except: [...])`; 13 `preventRequestForgery(except: [...])`, and
  `originOnly: true` / `allowSameSite: true`, which relax origin checks),
  `withoutMiddleware(...)` on the CSRF class, state-changing GET routes (e.g. `GET /account/delete`),
  forms missing `@csrf` (would fail, so usually not exploitable, but signals a pattern),
  session cookies with `same_site => 'none'`.
- API routes using session auth (Sanctum SPA) are CSRF-protected by Sanctum's stateful middleware;
  token-authenticated API routes do not need CSRF.
- Webhook routes excluded from CSRF must verify a provider signature.

## Mass assignment (A04 Insecure Design / A01)

Vulnerable:
```php
class User extends Model { protected $guarded = []; }           // everything assignable
User::create($request->all());                                     // includes is_admin, role, team_id...
$user->update($request->except('password'));                       // denylist
$post->fill($request->input())->save();
Model::unguard();                                                  // global
```

Safe:
```php
protected $fillable = ['name', 'email'];                           // explicit allow-list
$user->update($request->validated());                              // only validated keys
$user->update($request->safe()->only(['name', 'email']));
```

Check sensitive columns in `$fillable`: `is_admin`, `role`, `role_id`, `permissions`, `team_id`,
`tenant_id`, `user_id` (ownership), `email_verified_at`, `balance`, `price`, `status`, `approved`.
Validation alone does not protect against extra keys if the code uses `$request->all()`.
Note `validated()` for arrays: `'items' => 'array'` without key rules lets arbitrary nested keys
through; prefer `'items' => 'array:name,qty'` or `items.*.name` rules.

## Insecure deserialization (A08 Software and Data Integrity Failures)

- `unserialize($request->input(...))`, `unserialize(base64_decode($cookie))`, or unserializing data
  from caches/queues that users can influence. PHP object injection can lead to RCE through gadget
  chains in installed packages.
- Fix: use `json_decode`; if `unserialize` is unavoidable, `unserialize($data, ['allowed_classes' => false])`
  or an explicit class list.
- A leaked `APP_KEY` lets attackers forge encrypted payloads. Laravel 13 new apps set
  `cache.serializable_classes => false`; recommend it for apps storing data in shared caches.
  Laravel 13 new skeletons also default sessions to JSON serialization.
- `phar://` stream wrapper deserialization was mitigated in PHP 8.0 (metadata no longer unserialized
  automatically), but file functions on user-controlled paths remain a path-traversal risk.

## Path traversal (A01)

Vulnerable:
```php
return response()->download(storage_path('app/reports/' . $request->input('file')));
return Storage::get('invoices/' . $request->query('name'));
include resource_path("views/partials/{$request->page}.php");
```

Safe: look up files by database ID with an authorization check, or reduce the input to a basename
and validate it against an allow-list / regex (`^[a-z0-9-]+\.pdf$`), then confirm the resolved
`realpath()` stays inside the intended directory. Flysystem v3 (Laravel 9+) rejects paths that
traverse above the disk root, but plain PHP file functions (`file_get_contents`, `fopen`,
`response()->download()` with absolute paths, `include`) do not.

## SSRF (A10 Server-Side Request Forgery)

Sinks: `Http::get($url)`, `file_get_contents($url)`, `fopen($url)`, `curl_exec`, image/URL preview
fetchers, webhook URL registration, PDF renderers loading remote assets, XML parsers loading external
resources, `Storage::disk('s3')` with user-controlled endpoints.

Risks: access to cloud metadata (`169.254.169.254`), internal admin panels, Redis/Elasticsearch,
`localhost` services; port scanning.

Remediation:
- Allow-list destination hosts where possible.
- Otherwise: require `https`, resolve DNS and reject private, loopback, link-local and reserved
  ranges (IPv4 and IPv6), **pin the resolved IP** for the actual request (avoid DNS rebinding), disable
  redirects (`Http::withoutRedirecting()`) or re-validate each hop, set timeouts, limit response size.
- Run fetchers in isolated workers/networks with egress controls.

## Command injection (A03)

Sinks: `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen`, backticks,
`Process::run("... $input")` (Laravel 10+ Process facade with a string command uses a shell).
Fix: avoid the shell; use `Process::run(['convert', $in, $out])` (array form, no shell interpolation)
or `escapeshellarg()` per argument, and validate inputs against allow-lists.

## Code execution / dangerous functions

`eval`, `assert` with strings (removed in PHP 8 for string evaluation), `create_function` (removed),
`preg_replace` with `/e` (removed), dynamic `include`/`require` with input, `call_user_func($request->fn)`,
`app($request->class)` / `new $className` from input (arbitrary class instantiation), Blade
compilation of user strings (`Blade::render($userTemplate)`): treat as Critical when reachable.

## Open redirect (A01)

`redirect($request->input('next'))`, `redirect()->to($request->query('url'))`, `Redirect::away($input)`.
`redirect()->intended()` is safe (session-stored). Fix: allow relative paths only
(`str_starts_with($next, '/') && ! str_starts_with($next, '//')`) or allow-list hosts. Usually Medium
(phishing, OAuth token theft when chained).

## XML External Entities (A05)

`libxml` in PHP 8 disables external entity loading by default. Flag `LIBXML_NOENT`, `LIBXML_DTDLOAD`,
or `libxml_disable_entity_loader(false)` (deprecated) on untrusted XML.

## Information disclosure

- Models serialized to JSON without `$hidden` for `password`, `remember_token`, 2FA secrets, API keys.
  Prefer API Resources with explicit fields.
- Inertia shared props and Livewire public properties are visible in page source/network.
- Exceptions with `APP_DEBUG=true`, stack traces in API error responses, `phpinfo()`.
- Logs containing passwords/tokens: `Log::info($request->all())`. Ensure `dontFlash` covers password
  fields; use `#[\SensitiveParameter]` (PHP 8.2+) on functions receiving secrets.

## Business logic

Race conditions on balances/coupons/stock (missing `lockForUpdate()`/atomic updates/unique
constraints), negative quantities, client-supplied prices, replayable one-time tokens, skippable
workflow steps. Often High even though no "classic" vulnerability exists.
