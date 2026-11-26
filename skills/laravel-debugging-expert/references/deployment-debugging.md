# Deployment, Web Server, Composer, Autoload and Permission Debugging

Official docs:
- Laravel deployment: https://laravel.com/docs/12.x/deployment
- Laravel configuration and caching: https://laravel.com/docs/12.x/configuration
- Filesystem / storage link: https://laravel.com/docs/12.x/filesystem
- Composer CLI: https://getcomposer.org/doc/03-cli.md
- Composer autoload optimization: https://getcomposer.org/doc/articles/autoloader-optimization.md
- PHP-FPM configuration: https://www.php.net/manual/en/install.fpm.configuration.php
- OPcache: https://www.php.net/manual/en/opcache.configuration.php
- Nginx FastCGI module: https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html

## "Works locally, fails on the server" checklist

1. **PHP version and binary**: CLI (`php -v`) and FPM can be different versions on the same host.
   Check `php-fpm -v` / the FPM pool in use, and `composer check-platform-reqs` for extensions.
2. **Cached configuration**: `bootstrap/cache/config.php` built with another environment's values,
   or `env()` used outside `config/` (returns `null` once config is cached).
3. **Case-sensitive file system**: `App\Services\PdfService` in `app/Services/PDFService.php` works on
   macOS/Windows, fails on Linux with `Class not found`. Same for views (`View::make('Emails.welcome')`)
   and config file names.
4. **Missing build step**: `composer install --no-dev`, `npm run build` (Vite manifest missing →
   `Vite manifest not found at: public/build/manifest.json`), migrations not run.
5. **Dev-only dependency used in production code** (e.g. a Faker call in a seeder run in prod, or a
   debug helper package) removed by `--no-dev`.
6. **Long-running processes running old code**: queue workers, Horizon, Octane, `schedule:work`.
7. **OPcache** with `opcache.validate_timestamps=0` serves old bytecode until PHP-FPM is reloaded.
   With symlinked release directories (Envoyer/Deployer), also check `realpath_cache` and use
   `$realpath_root` in Nginx `fastcgi_param SCRIPT_FILENAME`.

Typical deploy order (adapt to the project's tooling):
`composer install --no-dev --optimize-autoloader` → `npm ci && npm run build` (if built on server)
→ `php artisan migrate --force` → `php artisan optimize` (11+: caches config, events, routes and
views; 10: config and routes, so add `event:cache`/`view:cache` if wanted) →
reload PHP-FPM → `php artisan queue:restart` / `horizon:terminate`.

## Permissions and storage

Errors:
- `The stream or file "storage/logs/laravel.log" could not be opened in append mode: Failed to open stream: Permission denied`
- `file_put_contents(storage/framework/views/...): Failed to open stream: Permission denied`
- `The bootstrap/cache directory must be present and writable.`

Causes and safe fixes:
- `storage/` and `bootstrap/cache/` must be writable by the PHP-FPM user (often `www-data`, `nginx`,
  or the deploy user). Fix ownership/group, not world permissions:
  `sudo chown -R <deploy-user>:www-data storage bootstrap/cache` and
  `sudo chmod -R ug+rwX storage bootstrap/cache` (adjust user/group to the server).
  **Never `chmod -R 777`.**
- A root-run cron or `sudo php artisan ...` created root-owned files (especially new daily log files).
  Run artisan as the web/deploy user (`sudo -u www-data php artisan ...`).
- SELinux (RHEL/CentOS/Fedora) blocks writes even with correct Unix permissions: check
  `ls -Z` and audit logs; the fix is the right SELinux context, not disabling SELinux.
- Missing directories after a fresh clone (`storage/framework/{cache,sessions,views}`) because
  `.gitignore` excluded them: recreate them (Laravel ships `.gitignore` placeholders).

Storage link:
- `php artisan storage:link` creates `public/storage` → `storage/app/public`. Files 404 when the link
  is missing, points at an old release directory, or the web server disallows symlinks
  (`disable_symlinks` in Nginx, `Options FollowSymLinks` in Apache).
- `Storage::url()` uses the disk `url` (`APP_URL` + `/storage`); wrong `APP_URL` gives wrong links.
- Since Laravel 12 the `local` disk root defaults to `storage/app/private` (previously `storage/app`); files written with
  `Storage::disk('local')` are not web-accessible (by design).

## Composer and autoload

| Symptom | Check / fix |
|---|---|
| `Class "App\X" not found` | Namespace matches path and **case**; class name matches file name; `composer dump-autoload` |
| Works until `composer dump-autoload -o` / `--classmap-authoritative` | A class outside PSR-4 paths, or generated at runtime; authoritative classmap never falls back to the filesystem |
| `Class "Vendor\Package\ServiceProvider" not found` after removing a package | Stale `bootstrap/cache/packages.php` / `services.php`: delete those two files (regenerated) or run `php artisan package:discover` |
| `Your requirements could not be resolved` | Run `composer why-not vendor/package <version>` to see the blocking constraint |
| `Your Composer dependencies require a PHP version ">= 8.x"` (from `vendor/composer/platform_check.php`) | Server PHP is older than the version used to install; align versions or set `config.platform.php` deliberately |
| `composer.lock` out of date warning | `composer.json` changed without `composer update <pkg>`; **do not** run full `composer update` in production |
| Memory exhausted during install | `COMPOSER_MEMORY_LIMIT=-1 composer install` (on the build machine) |

Useful read-only commands: `composer validate`, `composer diagnose`, `composer show <pkg>`,
`composer why <pkg>`, `composer why-not <pkg> <ver>`, `composer outdated --direct`,
`composer check-platform-reqs`.

Compare lock vs installed: if `vendor/composer/installed.json` disagrees with `composer.lock`
(someone ran `composer update` on the server or `vendor/` is stale), run `composer install`.

## PHP-FPM

| Symptom | Likely cause |
|---|---|
| 502 Bad Gateway | FPM not running, socket path/port mismatch between Nginx `fastcgi_pass` and FPM `listen`, socket permissions (`listen.owner`/`listen.group`), FPM worker crashed (segfault in an extension) |
| 504 Gateway Timeout | Request exceeded `fastcgi_read_timeout` (Nginx); also check PHP `max_execution_time` and FPM `request_terminate_timeout` |
| `server reached pm.max_children setting` in FPM log | All workers busy: slow requests or too few workers; find the slow requests before raising the limit (each worker costs memory) |
| `Allowed memory size of N bytes exhausted` | Real memory problem (loading huge collections), or `memory_limit` too low for the task |
| `upstream sent too big header` | Large cookies/headers: raise `fastcgi_buffer_size`/`fastcgi_buffers`, or reduce cookie size |

FPM slow log (`request_slowlog_timeout`, `slowlog`) captures a stack trace of requests slower than
the threshold: very effective for 504s.

## Nginx

Minimum correct server block elements (from the Laravel deployment docs):
- `root /path/to/app/public;`
- `index index.php;`
- `location / { try_files $uri $uri/ /index.php?$query_string; }`
- `location ~ ^/index\.php(/|$) { fastcgi_pass unix:/var/run/php/php8.x-fpm.sock; fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name; include fastcgi_params; fastcgi_hide_header X-Powered-By; }`
- `location ~ /\.(?!well-known).* { deny all; }` (protects `.env`, `.git`)

Errors:
- `413 Request Entity Too Large`: `client_max_body_size` (also align PHP `upload_max_filesize` and
  `post_max_size`; when `post_max_size` is exceeded PHP silently empties `$_POST`/`$_FILES`, which
  shows up in Laravel as a 419 or as validation "field is required").
- Every route 404 except `/`: `try_files` missing or wrong `root`.
- PHP file downloaded instead of executed: the PHP `location` block does not match.

## Apache

- `DocumentRoot` must be `public/`; `AllowOverride All` (or equivalent rules) so `public/.htaccess`
  rewrites work; `mod_rewrite` enabled (`a2enmod rewrite`).
- `Authorization` header missing in Laravel with PHP-FPM/CGI: keep the `.htaccess` rule that copies
  `HTTP_AUTHORIZATION`, or add `CGIPassAuth On`.
- `AH01630: client denied by server configuration`: `Require all granted` missing for the directory.

## Shared hosting

If the host cannot point the document root to `public/`, do not move `index.php` into the project
root without understanding that this exposes `.env`, `storage/`, and `vendor/` over HTTP. Prefer a
host that allows setting the document root, or a subdomain pointed at `public/`.
