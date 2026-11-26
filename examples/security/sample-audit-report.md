# Security Audit Report: Example Shop (sample)

> Sample output following `skills/laravel-security-auditor/assets/audit-report-template.md`.
> The application, findings and results are fictional.

| Item | Value |
|---|---|
| Date | 2026-11-26 |
| Auditor | AI-assisted review (laravel-security-auditor) |
| Scope | `example/shop` @ `main` (a1b2c3d): `app/`, `routes/`, `config/`, `resources/views/` |
| Out of scope | Infrastructure, payment provider, production testing |
| Laravel / PHP | Laravel 11.31 (end of life since 2026-03-12) / PHP 8.3 |
| Method | Static review, `security-scan.php`, `composer audit --locked`, feature tests run locally by the team |

## Executive summary

The application uses Laravel's authentication scaffolding correctly and escapes output consistently.
Two access-control flaws allow users to reach other customers' data or escalate privileges and
should be fixed before the next release. The framework version no longer receives security fixes.

| Severity | Count |
|---|---|
| Critical | 1 |
| High | 1 |
| Medium | 2 |
| Low | 1 |
| Informational | 1 |

## Findings summary

| ID | Severity | Status | Title | Location |
|---|---|---|---|---|
| LSA-001 | Critical | Confirmed | Users can grant themselves the admin role | `ProfileController.php:22` |
| LSA-002 | High | Confirmed | Invoice download IDOR | `Billing/InvoiceController.php:41` |
| LSA-003 | Medium | Confirmed | No rate limiting on password reset | `routes/web.php:30` |
| LSA-004 | Medium | Confirmed | Laravel 11 is end of life | `composer.lock` |
| LSA-005 | Low | Confirmed | Missing HSTS and CSP headers | web server config |
| LSA-006 | Info | Potential | Sanctum tokens never expire | `config/sanctum.php:49` |

## Detailed findings

LSA-001 and LSA-002 are documented in full in [mass-assignment-role.md](mass-assignment-role.md)
and [idor-invoice-download.md](idor-invoice-download.md).

### LSA-003: No rate limiting on password reset
- **Severity:** Medium
- **Status:** Confirmed
- **Location:** `routes/web.php:30` (`POST /forgot-password`)
- **Category:** Identification and Authentication Failures (OWASP A07:2021)
- **Description:** The custom password reset route has no `throttle` middleware.
- **Evidence:** `Route::post('/forgot-password', [PasswordResetController::class, 'store']);` has no
  middleware. No limiter is defined for it in `AppServiceProvider`.
- **Impact:** Attackers can send unlimited reset emails (abuse, email reputation damage) and probe for
  account existence.
- **Remediation:** `RateLimiter::for('password-reset', fn (Request $r) => Limit::perMinute(3)->by(Str::lower($r->input('email')).'|'.$r->ip()));`
  and `->middleware('throttle:password-reset')`.
- **Verification:** a feature test posting 4 times within a minute gets HTTP 429 on the 4th request.

## Positive observations

- All forms include `@csrf`; no CSRF exclusions except the payment webhook, which verifies signatures.
- Uploads use `store()` on a private disk with `File::types(['pdf'])->max(5120)`.
- No raw SQL with interpolated input was found.

## Dependency audit

| Tool | Command | Result |
|---|---|---|
| Composer | `composer audit --locked` | 0 advisories (run by the team on 2026-11-26) |
| npm | `npm audit --omit=dev` | Not run (no network access in the review environment) |

## Limitations

- Livewire components in `app/Livewire/Admin` were not reviewed (out of time).
- No dynamic testing beyond the team's local feature tests.
- Static analysis cannot prove absence of vulnerabilities.

## Recommended next steps

1. Fix LSA-001 and LSA-002 and add the regression tests.
2. Add rate limiting (LSA-003).
3. Plan the upgrade to Laravel 13 (LSA-004).
