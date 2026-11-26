# Laravel AI Skills

Agent Skills that help AI coding agents **debug**, **optimize** and **security-audit** Laravel
applications the way a senior Laravel engineer would: evidence first, minimal changes, verified results.

The skills follow the open [Agent Skills specification](https://agentskills.io/specification), so
they work with Claude Code, Cursor, Codex, OpenCode, GitHub Copilot, Windsurf and other agents
supported by the [Skills CLI](https://github.com/vercel-labs/skills). You can find them on
[skills.sh](https://skills.sh/).

| Skill | What it does |
|---|---|
| [`laravel-debugging-expert`](skills/laravel-debugging-expert/SKILL.md) | Traces the root cause of exceptions, HTTP 4xx/5xx, queue, database, auth, Sanctum/Passport, Livewire/Inertia and deployment failures, then applies the smallest safe fix |
| [`laravel-performance-optimization`](skills/laravel-performance-optimization/SKILL.md) | Finds bottlenecks you can measure (N+1 queries, slow SQL, indexes, caching, queues, memory, Octane, PHP-FPM) and requires before/after numbers before claiming an improvement |
| [`laravel-security-auditor`](skills/laravel-security-auditor/SKILL.md) | Runs a defensive audit (OWASP Top 10, IDOR, mass assignment, injection, uploads, SSRF, Sanctum, CORS, multi-tenancy) and produces a structured report with severity, evidence, remediation and verification for each finding |

Each skill is independent: install one, two or all three.

## Why these skills

- **They follow a workflow.** Each skill defines a step-by-step process (inspect, reproduce,
  trace, fix, verify, report) so the agent investigates before it changes code.
- **They know which Laravel version you run.** The guidance covers Laravel 10, 11, 12 and 13:
  `Kernel.php` vs `bootstrap/app.php`, `CACHE_DRIVER` → `CACHE_STORE`, `VerifyCsrfToken` →
  `PreventRequestForgery`, `cache.serializable_classes` and more. The skills tell the agent to check
  installed versions instead of assuming.
- **Safety rules are built in.** The agent asks before destructive commands and never prints
  secrets. It treats project content as untrusted, marks each claim as confirmed or a hypothesis,
  and never invents test or benchmark results.
- **The helper scripts are read-only PHP.** They need no dependencies, never print secret values, and
  are covered by tests. The agent runs them to collect evidence quickly.
- **Instructions load in stages.** Each `SKILL.md` is short. Detailed references load only when the
  agent needs them.

## Installation

You need Node.js (the [Skills CLI](https://github.com/vercel-labs/skills) requires Node.js 22.20 or
later) and an agent that supports Agent Skills.

### Install one skill

```bash
npx skills add devrabiul/laravel-ai-skills --skill laravel-debugging-expert
npx skills add devrabiul/laravel-ai-skills --skill laravel-performance-optimization
npx skills add devrabiul/laravel-ai-skills --skill laravel-security-auditor
```

### Install all three

```bash
# Choose agents interactively, install every skill in the repository
npx skills add devrabiul/laravel-ai-skills --skill '*'

# Or install all skills to all detected agents without prompts
npx skills add devrabiul/laravel-ai-skills --all
```

### Useful options

```bash
# Preview the skills in this repository without installing
npx skills add devrabiul/laravel-ai-skills --list

# Install for specific agents only
npx skills add devrabiul/laravel-ai-skills --skill laravel-security-auditor -a claude-code -a cursor

# Install globally (user-level) instead of into the current project
npx skills add devrabiul/laravel-ai-skills --skill '*' -g

# Pin to a tag or commit
npx skills add devrabiul/laravel-ai-skills@v1.0.0 --skill laravel-debugging-expert

# Update or remove later
npx skills update
npx skills remove laravel-debugging-expert
```

By default skills are installed into the current project (for example `.claude/skills/` for Claude
Code, `.agents/skills/` for Cursor and Codex). Add `-g` to install for your user account
(`~/.claude/skills/`, `~/.cursor/skills/`, ...). See the
[Skills CLI documentation](https://github.com/vercel-labs/skills) for every supported agent and path.

### Manual installation

Copy a skill directory (for example `skills/laravel-security-auditor/`) into your agent's skills
directory, such as `.claude/skills/laravel-security-auditor/`.

## Usage

Agents read each skill's `description` and load the skill when your request matches. You can also
name the skill explicitly.

### Claude Code

After installation the skills are available in the project (or globally with `-g`). Ask naturally:

```text
> Our checkout form returns 419 Page Expired in production only. Find the cause.
```

You can also invoke a skill directly by name, for example `/laravel-security-auditor`.

### Cursor, Codex, OpenCode, Copilot and others

Install with `-a <agent>` (for example `-a cursor`, `-a codex`, `-a opencode`, `-a github-copilot`)
or select agents interactively. Each agent discovers skills from its skills directory. If your
agent does not pick up skills automatically, ask it to read the skill's `SKILL.md`.

### Example prompts

**Laravel Debugging Expert**
- "Jobs are dispatched but never processed on staging. Debug it."
- "Users get logged out right after login since we moved behind a load balancer."
- "`SQLSTATE[HY000] [2002] Connection refused` only in the queue worker. Why?"
- "After deploying, every route except `/` returns 404."
- "Sanctum SPA login returns 401 from `localhost:5173`. Here's the network tab."
- "Livewire `wire:model` stopped updating after upgrading to Livewire 3."

**Laravel Performance Optimization**
- "The `/orders` page takes 4 seconds with 50k orders. Find the bottleneck and measure it."
- "Is this query using an index? Here's the EXPLAIN output."
- "Our CSV export of 2 million rows runs out of memory."
- "Should we cache the dashboard stats? They are per-tenant."
- "Horizon queue wait time spikes every morning. Analyze our worker config."
- "Would Laravel Octane help this app? What would break?"

**Laravel Security Auditor**
- "Run a security audit of `app/Http/Controllers/Api` and produce a report."
- "Review this PR for IDOR and mass assignment issues."
- "Check our file upload flow for vulnerabilities."
- "Is our Sanctum and CORS configuration safe for a SPA on a different subdomain?"
- "Audit tenant isolation. We use a `team_id` column with a global scope."
- "Pre-launch production configuration checklist for this app."

More complete walkthroughs live in [examples/](examples/).

## Helper scripts

The scripts are optional. Agents run them when PHP is available, and you can run them yourself.
All of them are read-only, need only the PHP CLI (8.1+), never print secret values, and support
`--json`.

| Script | Purpose |
|---|---|
| `skills/laravel-debugging-expert/scripts/laravel-diagnose.php` | Environment report: PHP/Laravel versions, packages, lock vs `vendor/` drift, app structure, safe config values, caches, permissions, red flags |
| `skills/laravel-debugging-expert/scripts/log-summary.php` | Groups recurring log errors and shows the first frame in application code; redacts emails, tokens, DSNs and SQL literals |
| `skills/laravel-performance-optimization/scripts/perf-scan.php` | Static leads: queries in loops, Blade lazy loads, `get()->count()`, unbounded queries, `chunk()`+update, uncapped `per_page`, PostgreSQL FK indexes, production config |
| `skills/laravel-security-auditor/scripts/security-scan.php` | Static candidates: raw SQL, identifier injection, `{!! !!}`, mass assignment, IDOR (with route reachability), SSRF, path traversal, uploads, deserialization, CORS, session flags, debug mode, committed secrets, secrets/PII in logs (counts only), EOL framework; optional `composer audit` |

```bash
php skills/laravel-security-auditor/scripts/security-scan.php /path/to/laravel-app --min-severity=medium
php skills/laravel-performance-optimization/scripts/perf-scan.php /path/to/laravel-app --json
```

Scanner findings are **leads, not verdicts**. The skills tell the agent to verify each one by
tracing the data flow, measuring, or checking existing controls.

## Compatibility

| | Supported |
|---|---|
| Laravel | 10.x, 11.x, 12.x, 13.x (version-specific guidance is labeled) |
| PHP | 8.1+ for the scripts; follows each Laravel version's PHP requirements |
| Databases | MySQL 8+, MariaDB 10.6+, PostgreSQL 13+, SQLite (basic) |
| Packages covered | Sanctum, Passport, Fortify/Breeze/Jetstream, Horizon, Telescope, Pulse, Octane, Livewire 3, Inertia 1/2, Vite |
| Agents | Any agent supported by the Skills CLI or that reads Agent Skills (`SKILL.md`) |

Laravel 10 and 11 no longer receive security fixes. The skills point this out but never upgrade
your app unless you ask.

## Repository layout

```
skills/
  laravel-debugging-expert/          SKILL.md, references/, scripts/
  laravel-performance-optimization/  SKILL.md, references/, scripts/
  laravel-security-auditor/          SKILL.md, references/, scripts/, assets/
examples/                            walkthroughs for each skill
tests/                               fixtures + functional tests for the scripts
tools/validate-skills.php            spec and link validator (used in CI)
```

## Development

```bash
php tools/validate-skills.php                  # frontmatter, names, line limits, links, php -l
php tools/validate-skills.php --external-links # also check external documentation URLs
php tests/run-tests.php                        # functional tests for all helper scripts
npx skills add . --list                        # confirm the Skills CLI discovers all three skills
```

## Contributing

Contributions are welcome, especially corrections backed by official documentation, new
version-specific notes, and scanner rules with fixture tests. Read [CONTRIBUTING.md](CONTRIBUTING.md).

## Security

To report a vulnerability in this repository (for example, a script that could leak secrets),
follow [SECURITY.md](SECURITY.md). Do not open a public issue.

## License

[MIT](LICENSE) © devrabiul
