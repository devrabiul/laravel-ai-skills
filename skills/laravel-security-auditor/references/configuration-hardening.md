# Configuration, Secrets, Sessions, Cookies, Headers and Dependencies

Official docs (swap the version segment):
- Configuration / environment: https://laravel.com/docs/12.x/configuration
- Encryption and key rotation: https://laravel.com/docs/12.x/encryption
- Session: https://laravel.com/docs/12.x/session
- Deployment (Nginx config): https://laravel.com/docs/12.x/deployment
- Composer audit: https://getcomposer.org/doc/03-cli.md#audit
- OWASP Secure Headers Project: https://owasp.org/www-project-secure-headers/
- OWASP Session Management Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html
- MDN Content-Security-Policy: https://developer.mozilla.org/docs/Web/HTTP/Headers/Content-Security-Policy

## Debug mode and environment

| Check | Finding if violated |
|---|---|
| `APP_DEBUG=false` in production | Critical on public sites: stack traces with environment details, queries, paths. Historical example: CVE-2021-3129 (RCE in Ignition < 2.5.2 with debug enabled) |
| `APP_ENV=production` in production | Medium: some packages and Laravel features (e.g. `migrate` confirmation, Telescope/Horizon gates) depend on it |
| `APP_KEY` set, unique per app, not committed | Critical if a real key is committed/leaked: forge encrypted cookies/payloads, decrypt data |
| Telescope, Horizon, Pulse, log viewers gated | High if dashboards are reachable without authorization in production (`viewTelescope`, `viewHorizon`, `viewPulse` gates; default gates allow only `local`) |
| Debugbar not active in production | High: exposes queries, session, request data. Its `enabled` setting follows `APP_DEBUG` unless `DEBUGBAR_ENABLED`/config overrides it, so `APP_DEBUG=true` + Debugbar in `require` means it is on |
| No `phpinfo()`, test, or debug routes | Medium/High depending on content |

Laravel 11+ merges published config files with the framework's defaults, so a key missing from a
partial `config/*.php` falls back to the framework default (check the default before reporting).

Never read or print secret values during the audit. For committed secrets, check `git ls-files`
for `.env`, `*.key`, `*.pem`, `auth.json`, and grep config for hard-coded credentials
(`'password' => 'literal'`). Report location + redacted value + rotation advice. History may also
contain secrets (`git log -p -S 'APP_KEY='`): mention it rather than dumping history.

Key rotation: Laravel 11+ supports `APP_PREVIOUS_KEYS` so old data can still be decrypted after
rotating `APP_KEY`. Rotating invalidates sessions/cookies encrypted with the old key unless
previous keys are configured.

## Web server exposure

- Document root must be `public/`. Otherwise `.env`, `storage/logs`, `composer.json`, `.git` can be
  downloaded: Critical.
- Deny dotfiles: Nginx `location ~ /\.(?!well-known).* { deny all; }` (from Laravel's deployment docs).
- Only `index.php` should be executed by PHP-FPM.
- No backups/dumps in `public/` (`*.sql`, `*.zip`, `.env.bak`).

## Sessions and cookies (`config/session.php`)

| Setting | Recommended production value |
|---|---|
| `secure` (`SESSION_SECURE_COOKIE`) | `true` (HTTPS only). Medium if `false`/unset on HTTPS sites |
| `http_only` | `true` (default) |
| `same_site` | `lax` (default) or `strict`; `none` requires `secure` and weakens CSRF protection |
| `lifetime` / `expire_on_close` | Appropriate for data sensitivity (`SESSION_LIFETIME` in minutes) |
| `encrypt` (`SESSION_ENCRYPT`) | Consider `true` for sensitive session data at rest (database/redis stores) |
| `domain` (`SESSION_DOMAIN`) | As narrow as possible; `.example.com` shares cookies with every subdomain |
| `serialization` (13.x) | `json` in new skeletons, reducing object deserialization risk |

Cookie encryption: `EncryptCookies` middleware encrypts cookies by default; `$except` lists (10)
or `$middleware->encryptCookies(except: [...])` (11+) should not include sensitive cookies.

## HTTPS and proxies

- Force HTTPS at the web server/load balancer; `URL::forceScheme('https')` only as a supplement.
- `trustProxies(at: '*')` (11+) or `$proxies = '*'` (10) is acceptable only when the app is reachable
  exclusively through the proxy; otherwise clients can spoof `X-Forwarded-For` (rate-limit bypass,
  IP-based logic bypass) and `X-Forwarded-Proto`.

## Security headers

Laravel does not add most security headers by default. Check web server config, CDN, or a middleware:

| Header | Suggested value / note |
|---|---|
| `Strict-Transport-Security` | `max-age=31536000; includeSubDomains` once HTTPS is enforced everywhere |
| `Content-Security-Policy` | Start with report-only; nonce-based scripts (`Vite::useCspNonce()`) where possible |
| `X-Content-Type-Options` | `nosniff` |
| `X-Frame-Options` / CSP `frame-ancestors` | `DENY`/`SAMEORIGIN` or `frame-ancestors 'self'` (clickjacking) |
| `Referrer-Policy` | `strict-origin-when-cross-origin` |
| `Permissions-Policy` | Disable unused features (`camera=(), microphone=(), geolocation=()`) |
| Remove `X-Powered-By` | `expose_php=Off` in php.ini, `fastcgi_hide_header X-Powered-By` |

Missing headers are usually **Low** (Medium for missing HSTS on sensitive apps, or missing CSP where
XSS sinks exist).

## Encryption and sensitive data

- `encrypted` / `encrypted:array` casts for sensitive columns (2FA secrets, API keys of
  integrations, personal identifiers where required).
- Do not log sensitive data; `dontFlash` should include `password`, `password_confirmation`,
  `current_password` (Laravel defaults) and any custom secret fields.
- Backups and exports containing PII: access control, encryption, retention.

## Dependencies (A06 Vulnerable and Outdated Components)

- `composer audit` (Composer 2.4+) reports known advisories for installed packages from
  `composer.lock`; `composer audit --locked` checks the lock file without vendor. It contacts
  Packagist's advisory API. Recent Composer versions block installing package versions with active
  advisories by default (`policy.advisories.block`, which replaces the deprecated `audit.block-insecure`);
  check the installed Composer version's docs.
- `npm audit` / `pnpm audit` / `yarn npm audit` for frontend dependencies (relevant when built assets
  ship vulnerable client code, or for build-time supply chain).
- Framework version: Laravel 10 (security fixes ended 2025-02-04) and 11 (ended 2026-03-12) are end of
  life → at least Medium, higher if known advisories apply. 12 receives security fixes until
  2027-02-24.
- Abandoned packages (`composer show --outdated --direct`, `abandoned` warnings).
- `roave/security-advisories` (dev dependency) prevents installing known-vulnerable versions.
- Report advisory IDs (CVE/GHSA) and affected/fixed versions from the tool output; do not guess.
