# Operator Guide: Install, Upgrade, Health Checks and Diagnostics

The end-to-end path for an operator who installs, upgrades and watches a Pane
installation. It links to the detailed runbooks instead of repeating them:
[Hostinger](hostinger.md) (runtime and deploy workflow),
[Environment](environment.md) (settings), [App Install](app-install.md) (an
app's tables and maps), [Rollback](rollback.md) (backup, restore, rollback and
leaked secrets) and [Release Policy](release.md) (tags).

None of the steps below may print or paste secret values. Record key names,
versions, commits and pass/fail results, never `.env` contents.

## 1. Install on a Clean Server

1. **Runtime.** Check the host meets [Required Runtime](hostinger.md#required-runtime)
   (PHP 8.5+, the listed extensions, Composer, MySQL/MariaDB, document root on
   `public/`, writable `storage/` and `bootstrap/cache/`).
2. **Database.** Create an empty database and a user for it in hPanel. Installations
   that share one database are separated by `DB_TABLE_PREFIX` (Pane's own
   tables) and `APP_TABLE_PREFIX` (the app's tables); the two must not overlap.
3. **Environment.** Build the production `.env` from `.env.example` following
   [Environment](environment.md). Production needs `APP_ENV=production`,
   `APP_DEBUG=false`, a generated `APP_KEY`, the WorkOS keys, https `APP_URL`,
   `FRONTEND_URL` and redirect URIs, a real mailer, secure cookies and a
   `PANE_STATUS_PASSWORD`. The preflight in the next step rejects placeholder
   values and unsafe production settings, naming the key, never its value.
4. **Preflight.** Check the file before anything is uploaded:
   `./bash/hostinger-preflight.sh -e <env file> -d no`. It reports key names and
   pass/fail only. Without `-d no` it also checks the database connection.
5. **Deploy.** Store the `.env` content in the GitHub Environment secret
   (`PANE_ENV` in erme2/deploy, `PANE_PRODUCTION_ENV` for `pane.erme2.com`) and
   run the deploy workflow with migrations on (see [Hostinger](hostinger.md#github-actions-deployment)).
   The deploy uploads the tree, runs the preflight on the host, caches
   configuration and routes, runs `php artisan migrate --force` and then the
   smoke checks below.
6. **App data.** For an installation that serves an app, run
   `php artisan app:install <data folder>` (the erme2/deploy workflow does it).
   `--status` lists ran and pending migrations without changing anything. See
   [App Install](app-install.md).
7. **Mail worker.** Add one cron job running `php artisan schedule:run` every
   minute (it runs the `messages:send` queue worker, see
   [Email](hostinger.md#email)).
8. **First administrator.** On the server, run
   `php artisan pane:bootstrap-admin <email> --name="<name>"` before the first
   sign-in. Pane is invite-only: an unknown WorkOS user is rejected with
   `membership_required`. Sign in later with the same email. See
   [WorkOS and Latte Auth](workos-latte-auth.md#bootstrap-the-first-administrator).
9. **Verify.** Run the [health checks](#3-health-checks) and sign in through Latte.

## 2. Upgrade

1. Read the release notes and the tag's diff of `database/migrations`
   (`git diff --stat v<live> v<new> -- database/migrations`). With migrations,
   take the database backup first, as in
   [Backup Checkpoint Before Migrations](rollback.md#backup-checkpoint-before-migrations),
   and keep a copy of the live `.env` outside the installation.
2. If the release adds or changes environment keys, update the GitHub
   Environment secret first. A change that makes the production configuration
   unsafe stops the deploy at the preflight, before upload.
3. Run the deploy workflow with `ref` set to the new tag and migrations on (off
   when step 1 found none). Migrations are forward-only; never run
   `migrate:rollback`, `migrate:reset`, `migrate:fresh` or `db:wipe` on a real
   installation ([policy](rollback.md#migration-rollback-policy)).
4. When the installation serves an app whose data folder changed, the deploy
   runs `app:install` again; only pending migrations run, and changed maps are
   saved as new versions.
5. Run the [health checks](#3-health-checks). If they fail, follow
   [Rollback](rollback.md#rolling-back-the-application).

Development only: `bash/refresh.sh` and the test tables it can create wipe a
database (see [Bash Scripts](bash.md)). Never point them at a real installation.

## 3. Health Checks

The deploy workflow (`erme2/deploy`) runs the first four automatically and fails
the deploy when one fails. The rest are manual. Run all of them by hand after a
rollback or a restore:

| Check | Expected |
| --- | --- |
| `GET /` | the API documentation page (Swagger UI) |
| `GET /docs/openapi.json` | JSON with `"openapi": "3.1.0"` |
| `GET /api/v1/release` | `data.type` is `release` and `data.attributes.version` is the deployed version (the commit and ref are in the same attributes) |
| `GET /api/v1/session` and `GET /api/v1/installation/pane-admin-invitations` with `Accept: application/json` | `401` while signed out |
| `GET /api/v1/maps` with `Accept: application/json` (manual: the deploy does not call it) | `401` while signed out |
| `GET /status` with Basic auth (`pane` and `PANE_STATUS_PASSWORD`) | `200` with `status` `OK`; `503` means the password is not configured, `401` a wrong one |
| Browser | sign in through Latte, reload, sign out |

Timeouts the deploy uses:

- The whole job times out after 20 minutes. The deploy retries the SSH host key
  scan three times, 10 seconds apart.
- The smoke check `curl` calls set no timeout of their own: a host that does not
  answer is stopped only by the job timeout. When checking by hand, add
  `--max-time 30`.
- `/status` is not part of the deploy smoke check and does not report the
  mail worker. Watch the worker through the log (section 4): a worker that stops
  leaves messages unsent without an error on any HTTP check.
- The queue worker runs for at most 50 seconds per run (`--max-time`), so wait
  at least that long, plus the mail transport timeout, before treating a send
  as stuck.

## 4. Incident-Safe Diagnostics

Start with the cheapest sources and stop as soon as the cause is clear.

1. **Deploy run summary.** It lists the environment, URL, version, ref, commit
   and whether migrations ran. Its logs are safe to read: the workflows write
   the env file to a temporary runner file and print key names only.
2. **Release endpoint.** `GET /api/v1/release` shows which version and commit is
   live; compare it with the tag you expect.
3. **Application log.** Over SSH from the installation directory:
   - `tail -n 100 storage/logs/laravel.log` for the latest errors;
   - `grep -c "ERROR" storage/logs/laravel.log` to see whether errors are
     frequent;
   - `grep "messages:send finished" storage/logs/laravel.log | tail -n 5` to
     confirm the mail worker ran recently (one line per run).
4. **Web server access log**, for status codes, paths and timing of a failing
   request.
5. **Migration state.** `php artisan migrate:status` for Pane's own migrations
   and `php artisan app:install <data folder> --status` for an app's.

Rules while reading logs:

- Share a line only after reading it. A log line may hold an email address, a
  member or list name, or a request path; cut those out and keep the time,
  level, exception class and message.
- Never run `cat .env`, `php artisan env`, `php artisan config:show` on a
  secret key, `printenv` or `php artisan tinker` with `config()` on secrets,
  and never paste output of them. To check that a setting exists, run the
  preflight (key names and pass/fail only).
- Keep `APP_DEBUG=false`. Never turn it on in production to read an error: the
  page would print the environment.
- Set `LOG_LEVEL=info` on a deployed installation, not `debug` (the default in
  `.env.example`, for local work): debug logging can hold request details. Do
  not go above `info`: the `messages:send finished` worker heartbeat in the
  health checks is logged at info level and would disappear.
- Do not copy `storage/` or the log into a ticket or chat. Quote the exception
  class, the message and the time.
- If a secret did show up anywhere, follow
  [Leaked or Misconfigured Secrets](rollback.md#leaked-or-misconfigured-secrets).
