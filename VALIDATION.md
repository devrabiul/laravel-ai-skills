# Validation Report

Date: 2026-11-26. Environment: macOS, PHP 8.1.33 / 8.2.29 / 8.3.24 / 8.4.13 / 8.4.28, Node.js 22.23.4,
Skills CLI (`skills@latest` from npm, 1.9.x), Composer, Laravel 13.44.1 skeleton.

Only checks that were actually run are marked as passed.

## Tests performed and results

| # | Check | How | Result |
|---|---|---|---|
| 1 | SKILL.md frontmatter (name rules, name = directory, description ≤ 1024, compatibility ≤ 500, metadata string map, only spec keys) | `php tools/validate-skills.php` | ✅ Passed, 3/3 skills (descriptions 604 / 645 / 869 chars) |
| 2 | SKILL.md size (< 500 lines) | validator | ✅ Passed (174 / 134 / 156 body lines) |
| 3 | Internal relative links in all Markdown files | validator | ✅ Passed (39 files, 46 links) |
| 4 | External documentation links | `php tools/validate-skills.php --external-links` | ✅ Passed for laravel.com, php.net, postgresql.org, OWASP, getcomposer.org, agentskills.io, GitHub, skills.sh, MDN, Livewire, Inertia. ⚠️ 6 dev.mysql.com URLs returned HTTP 403 to the automated checker (bot protection); not verified by this tool |
| 5 | Script syntax | `php -l` on all scripts (validator) | ✅ Passed |
| 6 | Script functional tests (detections, false positives, exit codes, JSON, redaction) | `php tests/run-tests.php` | ✅ 92/92 passed on PHP 8.1, 8.2, 8.3, 8.4 |
| 7 | Secrets never printed | Test suite: fake secret markers in fixture `.env`/config/logs searched in every script's text and JSON output | ✅ Passed |
| 8 | Scripts on a real Laravel 13.44.1 skeleton (`composer create-project laravel/laravel`) | Ran all four scripts | ✅ Correct version/structure detection; security scan 0 findings; perf scan 1 correct lead (no lazy-loading guard); real `APP_KEY` absent from output |
| 9 | Repository-level discovery | `npx skills add . --list` | ✅ Found exactly 3 skills (fixtures/examples not discovered) |
| 10 | Individual installation | `npx skills add <repo> --skill laravel-security-auditor -a claude-code -a cursor -y --copy` in an empty project | ✅ Installed to `.claude/skills/` and `.agents/skills/` with references, scripts and assets |
| 11 | Install-all | `npx skills add <repo> --skill '*' -a claude-code -y --copy`, then `npx skills list` | ✅ All 3 skills installed and listed |
| 12 | Realistic prompt: debugging | An independent agent got only the skill and a real Laravel 13 app with two injected bugs (route shadowing, `.env` hidden by config cache) | ✅ Both root causes found and labeled confirmed; no files changed (diagnosis-only request respected); no secrets printed |
| 13 | Realistic prompt: performance | Independent agent, fixture app | ✅ Identified `chunk()`+update skip bug as the cause of unarchived rows, N+1s, unused full-table loads; no invented measurements; index proposal followed the EXPLAIN/cost protocol |
| 14 | Realistic prompt: security audit | Independent agent, fixture app | ✅ 25 findings in the template format, each with severity, status, location, evidence, impact, remediation and verification; secrets redacted in the report |
| 15 | Laravel/version claims | Claims checked against laravel.com docs (10.x–13.x), fruitcake/php-cors source, Composer docs | ✅ 17 claims checked; 6 corrected (local disk root is a 12.x change; 13.x `preventRequestForgery(except:)`; documented after-commit interfaces; Passport grant defaults; Composer `policy.advisories.block`; softened `token_prefix` / `throttleApi()` wording) |

Improvements made from the prompt tests: route-shadowing and "`.env` has no effect" triage rows;
value-level cached-config vs `.env` comparison in `laravel-diagnose.php` (static read, no
execution); safe `*:clear` command list; "Proposed fix (not applied)" wording; performance report
sections for effort, open questions and out-of-scope findings; `latestOfMany()` and `$with` cost
notes; nullable-boolean and builder-timestamp corrections; Debugbar/`APP_DEBUG` coupling; security
reachability field and scanner route annotation; redacted log secret scan (S150); explicit rule
against printing `.env`/log contents.

## Failed or not run

| Check | Status | Reason |
|---|---|---|
| Official `skills-ref validate` (agentskills/agentskills) | ⚠️ Not run locally | Installing the cloned package was blocked by the local sandbox policy. It is configured in CI (`.github/workflows/validate.yml`, job `reference-validator`) and will run on the first push |
| GitHub Actions workflows | ⚠️ Not run | The repository has not been pushed |
| Installation from `devrabiul/laravel-ai-skills` (GitHub) | ⚠️ Not run | The repository is not public yet; the same commands were verified against the local path |
| Interactive use inside Cursor / Codex / Copilot | ⚠️ Not run | Only installation paths were verified; activation behavior depends on each agent |
| dev.mysql.com links | ⚠️ Unverified | HTTP 403 to automated requests |

## Known limitations

- The scanners are regex/token heuristics. They produce leads, not proof; complex data flows
  (input passed through several functions) are missed, and dynamically built queries can be misread.
- Route reachability only understands common `routes/*.php` forms (`[Controller::class, 'method']`,
  `Route::resource`, `Route::controller`). Routes registered by packages or in service providers are
  not seen.
- `perf-scan.php` cannot know table sizes or whether an attribute is a relation; Blade lazy-load
  leads are low confidence.
- `laravel-diagnose.php` reports permissions for the user running it, which may differ from the
  PHP-FPM user, and reports CLI PHP settings, which may differ from FPM.
- Livewire guidance targets Livewire 3; the current Livewire major could not be verified (docs site
  refused automated access).
- Guidance links point at 12.x docs with an instruction to switch the version segment.

## Recommended improvements

1. Route-aware scanning using `php artisan route:list --json` when the app can boot (more accurate
   middleware/auth detection).
2. Scanner rules for unindexed `ORDER BY` columns, `$with` + unbounded queries, undefined relations
   accessed in Blade, and `paginate()` without rendered links.
3. An optional `--diff` mode to scan only files changed in a PR.
4. Add version-specific docs links (13.x) as Laravel 13 becomes the main supported line.
5. Track Livewire 4 and Inertia 2+ changes once verifiable.
