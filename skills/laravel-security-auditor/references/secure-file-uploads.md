# Secure File Uploads and File Serving

Official docs (swap the version segment):
- File validation: https://laravel.com/docs/12.x/validation#validating-files
- File storage: https://laravel.com/docs/12.x/filesystem
- Livewire uploads: https://livewire.laravel.com/docs/uploads
- OWASP File Upload Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html

## Review questions

1. **Who can upload?** Authenticated, authorized, rate-limited?
2. **What is validated?** Type, size, dimensions, count.
3. **Where is it stored?** Private disk vs public web root.
4. **How is it named?** Server-generated vs client-supplied names.
5. **How is it served?** Through a controller with authorization, or directly by the web server?
   With which `Content-Type` and `Content-Disposition`?
6. **Is it processed?** Image libraries, PDF/Office converters, archive extraction, CSV import.

## Validation

```php
use Illuminate\Validation\Rules\File;

$request->validate([
    'avatar' => ['required', File::image()->max(2 * 1024)->dimensions(Rule::dimensions()->maxWidth(4000))],
    'document' => ['required', File::types(['pdf'])->max(10 * 1024)],
]);
```

- `mimes:` / `File::types()` check the **content-guessed** MIME type and the matching extension
  set; `mimetypes:` checks MIME only. The client-sent `Content-Type` is never trusted by these rules.
  The `extensions:` rule (documented in 10.x+) additionally requires a specific user-assigned extension;
  the docs warn never to rely on the extension alone, so combine it with `mimes`/`File::types()`.
- `image` rule: Laravel 12+ excludes SVG unless explicitly allowed (`image:allow_svg` /
  `File::image(allowSvg: true)`). On 10/11, `image` **accepts SVG**: an XSS vector when served inline
  from the app origin.
- Always set `max` (kilobytes). Also align PHP `upload_max_filesize` / `post_max_size` and web server
  limits.
- Missing validation entirely (`$request->file('x')->store(...)` with no rules) → High if files are
  web-accessible.

## Storage and naming

Safe defaults:
```php
$path = $request->file('document')->store("documents/{$user->id}", 'local'); // random hashName, private disk
```

Findings:
- `->storeAs($dir, $file->getClientOriginalName())` or building paths from client names → path
  traversal (`../../`), overwriting other files, stored XSS via `.html`, and executable files if the
  directory is web-served. Use `hashName()` (what `store()` does) and keep the original name only as
  display metadata (sanitized).
- `move(public_path('uploads'), ...)` → files directly web-accessible; with a `.php` extension and a
  web server that executes PHP in that directory → **Critical (RCE)**.
- `getClientOriginalExtension()` trusts the client. Use `extension()` (guessed from content) or
  `guessExtension()`.
- Public disk (`storage/app/public` via `storage:link`) is world-readable by URL: fine for avatars,
  not for invoices, IDs, medical documents. Sensitive files → private disk (`local`, or S3 private
  objects) + authorized download route or short-lived `Storage::temporaryUrl()`.
- Since Laravel 12 the `local` disk root defaults to `storage/app/private`; older apps use `storage/app`.

## Serving files

```php
public function download(Document $document) {
    Gate::authorize('view', $document);
    return Storage::disk('local')->download($document->path, $document->display_name);
}
```

- Serve user-uploaded HTML/SVG/XML as attachments (`Content-Disposition: attachment`) or from a
  separate cookieless domain; add `X-Content-Type-Options: nosniff`.
- Ensure the web server never executes scripts in upload directories (Nginx: only `index.php`
  should be passed to FastCGI; the Laravel docs' config only matches `index.php`).
- Signed/temporary URLs: short expiry; do not log them.

## Processing

- Image processing libraries (GD, Imagick) have had vulnerabilities: keep them patched; re-encode
  images to strip metadata and payloads; consider ImageMagick `policy.xml` restrictions.
- Archive extraction: validate each entry path stays inside the target directory (zip slip), limit
  total uncompressed size and file count (zip bombs).
- CSV exports of user data: neutralize formula injection (cells starting with `=`, `+`, `-`, `@`,
  tab, carriage return).
- Office/PDF converters invoked via shell: array-form `Process::run([...])`, timeouts, sandboxing.

## Livewire uploads

- Temporary files are stored on `livewire.temporary_file_upload.disk` under `livewire-tmp`; apply
  validation **in the component** (`#[Validate('image|max:1024')]` or `$this->validate()`) before
  calling `store()`.
- Global temporary upload rules (`livewire.temporary_file_upload.rules`) limit size/types for
  pre-validation uploads.
- Authorize in the action that saves the file.
