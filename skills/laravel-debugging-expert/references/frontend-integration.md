# Livewire and Inertia Debugging

Check the installed major version first (`composer show livewire/livewire`,
`composer show inertiajs/inertia-laravel`, and the client adapter in `package.json`). Behavior below
is for **Livewire 3** and **Inertia 1.x/2.x** unless stated; verify against the docs for the
installed major.

Official docs:
- Livewire: https://livewire.laravel.com/docs
- Inertia: https://inertiajs.com/
- Laravel Vite: https://laravel.com/docs/12.x/vite

## Livewire

### Component not found / not rendering
- `Unable to find component: [name]`: component class location/namespace does not match
  `livewire.class_namespace`, name typo (kebab-case in Blade: `<livewire:user-profile />`), or a
  stale `bootstrap/cache` package manifest. `php artisan livewire:make` shows the expected location.
- Livewire 3 requires the component to have **a single root element**. Multiple roots produce an
  error or broken updates.
- Assets: Livewire 3 injects its JS automatically. If you also load Alpine manually, you get
  "Detected multiple instances of Alpine running": remove the manual Alpine include (Livewire 3
  bundles Alpine) or switch to manual bundling as the docs describe.

### Updates not happening / wrong values
- `wire:model` is **deferred** by default in Livewire 3 (sent with the next action). Use
  `wire:model.live` (or `.blur`, `.live.debounce.500ms`) for real-time updates. Livewire 2 code that
  relied on immediate updates breaks silently after upgrading.
- Lists without `wire:key` (unique per item) cause DOM diffing to mix up rows, inputs, or nested
  components.
- Public properties must be serializable types (scalars, arrays, models, collections, enums, Carbon,
  supported custom types via wireables/synthesizers). Closures, resources, and arbitrary objects fail.
- `Cannot mutate locked property`: the property has `#[Locked]` (intended security control: the
  client tried to change it). Do not remove `#[Locked]` to fix this; change the server-side flow.
- Computed properties (`#[Computed]`) are cached per request; `unset($this->propertyName)` busts it.

### 419 / "This page has expired" on Livewire requests
Same root causes as normal CSRF/session failures (see auth-debugging.md). Livewire sends the CSRF
token automatically; repeated 419s mean the session cookie is not persisting.

### File uploads
- Temporary uploads go to the `livewire-tmp` directory on the configured disk; failure usually means
  disk permissions, `upload_max_filesize`/`post_max_size`, or the validation rule in
  `livewire.temporary_file_upload.rules` (default max size is limited; check config).
- S3 temporary uploads need correct CORS on the bucket.

### Debugging technique
Open the browser Network tab and inspect the `/livewire/update` request: the response contains the
server error in local environments. With `APP_DEBUG=false`, read `storage/logs`.

## Inertia

### "All Inertia requests must receive a valid Inertia response, however a plain JSON response was received"
A controller returned `response()->json()` (or an API resource, or a redirect to an external URL)
to an Inertia visit. Return `Inertia::render()` or a redirect. For external redirects use
`Inertia::location($url)` (responds with 409 + `X-Inertia-Location`).

### 409 Conflict on navigation
The asset version changed (`version()` in `HandleInertiaRequests`, usually the Vite manifest hash).
Inertia responds 409 and the client does a full reload. Expected after deploys; a constant 409 loop
means the server computes a different version on every request (e.g. multiple servers with different
builds).

### Middleware
`App\Http\Middleware\HandleInertiaRequests` must be in the `web` group (Laravel 10 `Kernel.php`;
11+ `$middleware->web(append: [HandleInertiaRequests::class])`). Missing middleware → no shared
props, broken version handling.

### Validation and redirects
- Validation errors are flashed to the session and exposed as the `errors` prop; a missing session
  (API middleware group, stateless route) means errors never appear.
- Redirects after `PUT`/`PATCH`/`DELETE` must be 303; the Inertia middleware converts 302 → 303 for
  these methods automatically. A custom redirect path that bypasses the middleware can cause the
  browser to repeat the original method.
- Error bags: `useForm` / `router.post(url, data, { errorBag: 'createUser' })` must match.

### Shared data leaks and performance
`share()` runs on every request. Expensive queries there slow every page; use lazy closures
(`fn () => ...`). Passing whole models can leak hidden-by-design columns if `$hidden` is not set:
share explicit arrays or resources.

### SSR
`php artisan inertia:start-ssr` runs the SSR server; errors there appear in its process output, not
`laravel.log`. Code accessing `window`/`document` at import time breaks SSR.

## Vite

- `Vite manifest not found at: public/build/manifest.json`: run `npm run build` (production) or
  `npm run dev` (local). The `public/hot` file left over from a dev server makes Laravel load assets
  from the dev server URL in production: delete `public/hot` on the server.
- Mixed content / wrong asset host: `ASSET_URL` and trusted proxies (HTTPS detection).
