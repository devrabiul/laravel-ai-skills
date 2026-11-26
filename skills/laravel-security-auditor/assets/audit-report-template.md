# Security Audit Report: <Application Name>

| Item | Value |
|---|---|
| Date | YYYY-MM-DD |
| Auditor | <name / "AI-assisted review (laravel-security-auditor)"> |
| Scope | <repository, branch/commit, paths, environments> |
| Out of scope | <e.g. infrastructure, third-party services, production testing> |
| Laravel / PHP | <e.g. Laravel 12.x (security-fix support until 2027-02-24) / PHP 8.3> |
| Method | Static code review, configuration review, dependency audit, local verification (<list>) |

## Executive summary

<2–4 sentences: overall posture, most important risks, recommended priorities.>

| Severity | Count |
|---|---|
| Critical | 0 |
| High | 0 |
| Medium | 0 |
| Low | 0 |
| Informational | 0 |

## Findings summary

| ID | Severity | Status | Title | Location |
|---|---|---|---|---|
| LSA-001 | High | Confirmed | <title> | `app/Http/Controllers/...:42` |

## Detailed findings

### LSA-001: <title>
- **Severity:** <Critical | High | Medium | Low | Informational>
- **Status:** <Confirmed | Potential>
- **Location:** `<path>:<line>` (<route / method>)
- **Reachability:** <route + auth requirement | not reachable today (no route found)>
- **Category:** <e.g. Broken Access Control (OWASP A01:2021)>
- **Description:** <what is wrong>
- **Evidence:**
  ```php
  // minimal excerpt, secrets redacted
  ```
  Data flow: <source> → <sink>; missing control: <control>.
- **Impact:** <what an attacker can do; preconditions; affected data>
- **Remediation:**
  ```php
  // recommended fix
  ```
- **Verification:** <test/command proving the fix; e.g. feature test asserting 403 for another user's record>

<repeat per finding, ordered by severity>

## Positive observations

- <controls implemented well, e.g. "All forms use @csrf; Sanctum tokens have 60-minute expiry">

## Dependency audit

| Tool | Command | Result |
|---|---|---|
| Composer | `composer audit --locked` | <N advisories / not run (reason)> |
| npm | `npm audit --omit=dev` | <N advisories / not run (reason)> |

## Limitations

- <areas not reviewed, assumptions, things requiring runtime/business confirmation>
- Static analysis cannot prove absence of vulnerabilities.

## Recommended next steps

1. <prioritized actions>
