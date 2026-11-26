# Security Policy

## Scope

This policy covers the contents of this repository: the skill instructions, reference documents and
helper scripts. Examples of in-scope issues:

- A helper script that prints, writes or transmits secret values (e.g. from `.env`).
- A helper script that modifies files, executes project code, or makes network requests without
  being documented as doing so.
- Skill instructions that could lead an agent to perform destructive or unauthorized actions
  (for example, attacking systems outside the user's authorized scope, or running destructive
  commands without confirmation).
- Guidance that is dangerously wrong, such as recommending an insecure configuration as safe.

Vulnerabilities in Laravel itself should be reported to the Laravel team (see
https://laravel.com/docs/master/contributions#security-vulnerabilities). Vulnerabilities in the
Skills CLI or skills.sh should be reported to Vercel (https://security.vercel.com).

## Reporting a vulnerability

Please **do not open a public issue**. Use GitHub's private vulnerability reporting:
go to the repository's **Security** tab and choose **Report a vulnerability**
(https://github.com/devrabiul/laravel-ai-skills/security/advisories/new).

Include:
- affected file(s) and version/commit,
- a description of the issue and its impact,
- steps to reproduce (using fake data; never include real secrets),
- a suggested fix, if you have one.

You can expect an acknowledgement within 7 days. Fixes for confirmed issues are released as soon as
practical, and reporters are credited unless they prefer otherwise.

## Supported versions

Only the latest release on the default branch receives fixes.

## Safe use of the skills

- Use the Laravel Security Auditor only on codebases and environments you are authorized to audit.
- Review scanner output before sharing it; redaction is best-effort.
- The skills and scripts are provided under the MIT license without warranty. Automated findings do
  not replace a professional security assessment.
