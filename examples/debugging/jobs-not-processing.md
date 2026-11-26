# Queued jobs never run after a deploy

**Prompt**

> After today's deploy, order confirmation emails stopped. `jobs` table keeps growing. Horizon isn't
> installed; we use Supervisor with `queue:work`.

## Investigation

| Check | Command | Result |
|---|---|---|
| Connection | `php artisan config:show queue` | `default` = `database` (unchanged) |
| Worker running? | `supervisorctl status` | `laravel-worker:00 RUNNING`, uptime 9 days |
| Queue names | job class | `SendOrderConfirmation` now has `public $queue = 'mail';` (added in this deploy) |
| Worker args | Supervisor config | `php artisan queue:work database --queue=default` |

**Root cause (confirmed):** the deploy moved the job to the `mail` queue, but the worker only
listens to `default`. Separately, the worker has been running for 9 days and was **not restarted**
on deploy, so it runs old code (no `queue:restart` in the deploy script).

## Fix

1. Update the Supervisor command: `--queue=mail,default` (priority order), then
   `supervisorctl reread && supervisorctl update`.
2. Add `php artisan queue:restart` to the deploy script after migrations.
3. Existing pending jobs on `mail` will now be processed. No retry or flush is needed.
   The agent explicitly did **not** suggest `queue:retry all` (failed jobs were unrelated
   notifications and would have been re-sent).

## Verification

`php artisan queue:monitor database:mail --max=100` shows the backlog draining, and
`select count(*) from jobs where queue = 'mail'` reaches 0. A test order sends one email.
