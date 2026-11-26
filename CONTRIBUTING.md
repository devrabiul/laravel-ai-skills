# Contributing to Laravel AI Skills

Thanks for helping improve these skills. The goal is **accurate, verifiable, version-aware** guidance
that makes AI agents behave like careful senior Laravel engineers.

## Ground rules

1. **Cite official sources.** Every technical claim about Laravel, PHP, a database or a package must
   be verifiable in official documentation (laravel.com/docs, php.net, the package's docs/source,
   MySQL/PostgreSQL manuals, OWASP). Add or keep the URL in the relevant reference file.
2. **Label version-specific behavior.** If something differs between Laravel 10, 11, 12 and 13, say
   which versions it applies to. Do not claim universal compatibility.
3. **Do not invent APIs.** No Artisan commands, config keys, methods or flags that you have not
   verified exist.
4. **Keep `SKILL.md` lean.** It holds the workflow and the rules. Detailed material goes into
   `references/` (one level deep), and `SKILL.md` says when to read each file. Keep `SKILL.md` under
   500 lines.
5. **Keep skills independent.** A skill must not require another skill's files. Duplicate a short
   note rather than linking across skills.
6. **Safety first.** Scripts must be read-only, dependency-free (PHP CLI only), never print secret
   values, and handle errors with clear messages and documented exit codes. Security guidance must
   stay defensive: no exploit chains against real targets.

## Repository layout

```
skills/<skill-name>/SKILL.md        # frontmatter `name` must equal <skill-name>
skills/<skill-name>/references/     # focused reference docs
skills/<skill-name>/scripts/        # optional read-only helper scripts
skills/<skill-name>/assets/         # templates (e.g. report template)
examples/                           # walkthroughs (no SKILL.md files here)
tests/fixtures/                     # fake Laravel apps for script tests
tests/run-tests.php                 # functional tests
tools/validate-skills.php           # spec/link validator
```

Never add a `SKILL.md` outside `skills/<name>/`: the Skills CLI could discover it as a skill.

## Making changes

1. Fork and create a branch.
2. Make focused changes (one topic per pull request).
3. For scanner rules: add a positive case to `tests/fixtures/vulnerable-app`, make sure
   `tests/fixtures/clean-app` stays free of findings (or add a negative case to it), and add an
   assertion in `tests/run-tests.php`.
4. Run the checks:
   ```bash
   php tools/validate-skills.php
   php tests/run-tests.php
   npx skills add . --list        # requires Node.js 22.20+
   ```
5. Open a pull request using the template. Describe what changed, which docs you verified against,
   and which Laravel versions it affects.

## Frontmatter rules (Agent Skills specification)

- `name`: 1–64 characters, lowercase letters, digits and single hyphens, equal to the directory name.
- `description`: 1–1024 characters, says **what** the skill does and **when** to use it, with
  concrete keywords agents can match.
- Optional: `license`, `compatibility` (≤ 500 chars), `metadata` (string → string map; quote
  version numbers), `allowed-tools` (experimental).

Spec: https://agentskills.io/specification

## Writing style

- Imperative, concise, specific. Prefer tables and checklists for lookup material.
- Show the vulnerable/slow pattern and the fixed pattern side by side.
- State trade-offs and risks of each recommendation.
- No marketing language, invented statistics, or unverifiable claims.

## Reporting incorrect guidance

Open an issue with the "Incorrect or outdated guidance" template. Include the file, the claim, the
correct behavior, the Laravel version, and a link to the official documentation.

## Code of conduct

Be respectful and constructive. Assume good intent, focus on the technical content, and help
newcomers.
