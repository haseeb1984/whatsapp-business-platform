# Deployment Plan: Hostinger Business + Neon

## 1. Approved deployment topology

- **Hostinger Business:** Laravel/PHP application, public webhook/API routes, dashboard routes, and compiled React assets.
- **Neon PostgreSQL:** managed primary database accessed over TLS.
- **Meta Cloud API:** inbound/outbound WhatsApp messaging.
- **Groq:** initial AI provider.
- **Google Calendar API:** appointment availability and event synchronization.
- **Hostinger cron:** bounded database-queue, reminder, and reconciliation processing.
- **Vercel:** not used.

No additional paid hosting, database tier, queue service, or AI provider may be purchased without explicit approval.

## 2. Current application runtime

The repository contains a Laravel 13 / React / TypeScript / Inertia application with tenant-aware authentication and business configuration, official Meta WhatsApp Cloud API connection and webhook processing, encrypted message storage, a durable outbound message-row outbox, queued Meta delivery, a Groq-grounded FAQ assistant, a staff inbox/handover workflow, and a timezone-aware booking engine. Outbound text and approved-template messages commit to the database before the queue worker calls Meta; delivery states include pending, sending, sent, failed and unknown. Pending outbox rows are recovered by the scheduler, stale in-flight sends become unknown rather than being resent, and appointment reminders are finalized by the delivery worker. The platform console reports pending/sending/unknown/failed outbound counts without exposing message content. Booking includes service/staff availability, temporary holds, Google FreeBusy checks, calendar-backed confirmation/cancellation, WhatsApp booking conversations, reminder scheduling, approved-template reminders outside the 24-hour window, rescheduling, and reconciliation for ambiguous Google Calendar outcomes. Google OAuth uses PKCE and encrypted token storage, supports writable calendar selection and per-staff mappings, and includes token refresh/revocation. Business and platform dashboards, tenant search/pagination/CSV export, per-tenant usage metrics and append-only audit history are implemented. The latest merged-main verification is [workflow run 51365771225](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/51365771225) on merge commit `a4cac972e9c00e74672b75b67b0b35a680c8bf4d`; it passed the SQLite and PostgreSQL 16 feature suites, migration rollback/replay, Neon PDO configuration, frontend audit/build/page-chunk checks, Hostinger packaging/security checks, and PHP dependency audit. CI covers SQLite and PostgreSQL 16 feature suites, migration rollback/replay, Composer validation/audit, npm production audit, Vite production build and lazy-loaded Inertia page chunks. These automated checks do not prove live infrastructure acceptance. These checks do not prove live Neon, Hostinger, Meta, Google, SMTP, backup/restore, load or browser-accessibility acceptance. Production gates still include actual Neon connectivity/TLS and migration rehearsal, Hostinger PHP/PDO/cron validation, live Meta/Google/SMTP acceptance, security and load/abuse testing, browser profiling, backup/restore drill and Meta production onboarding.

Laravel 13 requires PHP 8.3 or higher. Hostinger's current PHP selector documentation lists PHP 8.2 and newer options, including 8.3–8.5. Select PHP 8.3+ for this application and verify required extensions in the actual site's PHP Info page. Do not assume the account's current PHP setting.

## 3. Important Hostinger shared-hosting constraints

Outbound WhatsApp sends now use a durable message-row outbox. The message creation transaction commits before `DeliverWhatsAppMessage` calls Meta; provider HTTP is outside conversation/appointment locks. The worker claims a pending row once, and ambiguous outcomes are marked `unknown` without automatic resend. The scheduler recovers lost pending-job dispatches and marks abandoned sending attempts unknown. This avoids holding database locks across provider network calls, but does not guarantee provider-side exactly-once delivery. Validate queue latency, worker timeout, lock contention and unknown-outcome operations in load tests before scaling production traffic.

Do not assume the Business plan supports persistent queue workers, Redis, Docker, WebSockets, or always-on background processes. The implementation uses short HTTP requests and bounded cron-invoked processing commands.

Cron-driven processing can introduce noticeable message response latency. It must be measured against agreed service expectations. If cron frequency, process limits, request timeouts, or resource limits are insufficient, propose a VPS/runtime change with cost and migration impact; do not silently add another provider.

## 4. Verify before deployment

Run the non-destructive runtime configuration preflight after setting the production environment variables:

```bash
php artisan platform:preflight --strict
```

It checks PHP 8.3+, PDO PostgreSQL/cURL/OpenSSL extensions, production/debug flags, HTTPS, PostgreSQL TLS, database queue after-commit and retry window, failed-job storage, persistent session/cache drivers, secure cookies, Meta app/webhook credentials, SMTP, Groq, Google OAuth and writable runtime directories. It also opens a real PostgreSQL connection with `SELECT 1`, verifies the Laravel migrations table, and compares every migration file in the release with the applied migration records. It never executes migrations or changes schema/data. In strict mode, an unreachable Neon endpoint, missing migration table, or any pending release migration fails preflight and lists pending migration names without exposing credentials or exception details. This connection check also verifies that the actual Hostinger PDO_PGSQL/libpq runtime can negotiate Neon TLS SNI; do not infer that from CI. It does not connect to Meta, Google or Groq and does not prove SMTP delivery. Run the preflight again after `config:cache` so checks reflect cached production configuration.


**Dependency reproducibility gate:** `composer.lock` and `package-lock.json` are committed on `main` through PR #6. CI validates the manifests and performs clean locked installs (`composer install` and `npm ci`), followed by Composer/npm production dependency audits and the Vite production build. Keep both lockfiles in sync with manifest changes; do not replace locked installs with floating dependency resolution.

The public, rate-limited `GET /health/ready` endpoint checks database connectivity, verifies that every migration file in the deployed release is recorded in the Laravel migrations table, and—when Laravel's database queue is selected—verifies the configured queue table contains the required Laravel columns (`id`, `queue`, `payload`, `attempts`, `reserved_at`, `available_at`, `created_at`). A missing migration table, pending migration, unreachable database, or incomplete queue schema returns HTTP 503 with only boolean check results; exception details, pending migration names, and credentials are never returned publicly. The CLI preflight lists pending migration names for authorized operators. The endpoint does not prove that cron workers are running or that Meta/Google credentials are valid; those require separate operational checks.

The scheduler and queue worker are separate cron responsibilities. The scheduler entry must invoke `php artisan schedule:run` every minute; the bounded worker entry invokes `php artisan queue:work database --stop-when-empty --max-time=20 --tries=3 --sleep=1 --timeout=45` at a cadence supported by the actual Hostinger plan. Confirm both commands, PHP CLI path, process limits, logs and effective schedule with `php artisan schedule:list` during the deployment rehearsal. Do not infer successful worker execution from a healthy readiness response.

The platform operations console reports the database queue backlog count, age in minutes of the oldest queued job, total Laravel failed jobs, and failures in the last 24 hours. Recent failure rows expose only the failed-job ID, queue name, and timestamp; serialized payloads and exception traces are deliberately excluded from the dashboard. Use restricted server-side access and Laravel's `queue:failed` / `queue:retry <uuid>` commands only after inspecting the underlying failure and confirming that the job is safe to retry. A retry of an outbound delivery job must be treated cautiously: the message outbox state and provider outcome may be ambiguous, so do not blindly retry a job that could send a duplicate WhatsApp message.

Failed Meta webhook events are retained with `status=failed` after their automatic retry budget is exhausted. After inspecting the event and correcting any underlying integration or data issue, an operator can replay one event with `php artisan webhooks:replay-failed <event-id>`. The command rejects non-failed events and events belonging to suspended or missing tenants; it never bulk-replays the dead-letter set. Monitor the platform console's failed queue count separately because webhook dead-letter rows and Laravel `failed_jobs` are distinct failure stores.


In Hostinger hPanel, verify the exact plan variant and current limits:
- PHP 8.3+ and required extensions (Ctype, cURL, DOM, Fileinfo, Filter, Hash, Mbstring, OpenSSL, PCRE, PDO, Session, Tokenizer, XML, and PDO PostgreSQL);
- Composer availability or supported deployment workflow;
- Node.js version and build tooling (Vite 8 requires a supported modern Node.js runtime; Node 22 is the target for local/CI builds);
- document root and public directory configuration;
- SSH access and deployment options;
- cron frequency and execution time limits;
- process/entry-process limits, memory, CPU and inode limits;
- outbound HTTPS connectivity to Meta, Groq, Google, and Neon;
- SSL certificate and custom-domain routing;
- backup and restore options.

The actual Hostinger account has not been inspected through a connected account tool; these checks remain outstanding. For production, set `SESSION_SECURE_COOKIE=true`, keep `APP_DEBUG=false`, and never regenerate `APP_KEY` after encrypted integration credentials have been stored.

## 5. Neon configuration

- Use a separate Neon project/database for development and production.
- The current Neon project has connection pooling disabled; use its direct endpoint unless pooling is explicitly enabled later.
- The Hostinger PDO_PGSQL client must be linked against libpq 14+ for Neon TLS SNI support. An older libpq client can fail with `Endpoint ID is not specified`.
- Set `DB_CONNECTION=pgsql` and `DB_SSLMODE=require`. Use either a complete `DB_URL` URI or explicit `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD` values; do not leave conflicting values in both forms.
- For PDO_PGSQL/libpq builds that still return `Endpoint ID is not specified`, set `DB_ENDPOINT` to the endpoint ID at the start of `DB_HOST` (for this Neon host: `ep-silent-fire-bda4y7ca`). When `DB_ENDPOINT` is set, the `pgsql` connection uses `NeonPostgresConnector`, which appends Neon's documented raw libpq startup option (`options='endpoint=<id>'`) to the PDO PostgreSQL DSN; without `DB_ENDPOINT`, Laravel's native PostgreSQL connector is used. The optional `neon` connection alias is also available, but `pgsql` is the recommended Hostinger setting. Prefer SNI-capable libpq 14+; this option is a fallback for older Hostinger builds. Do not embed the endpoint in the password unless Neon support confirms it is necessary; keep SCRAM-SHA-256 authentication.
- Keep the connection string only in server environment variables; never commit it.
- Run migrations from a controlled deployment command.
- Monitor compute hours, storage, network transfer, active connections, and branch usage.
- Treat free-tier limits as development/early-test constraints, not a production capacity guarantee.
- Configure backup/restore expectations and test recovery.

## 6. Environment variables

The committed `.env.example` contains placeholder-only values. Configure real values in the hosting environment:
- APP_ENV=production, APP_KEY (stable and backed up), APP_DEBUG=false, APP_URL
- DB_CONNECTION=pgsql, DB_URL, DB_SSLMODE=require
- QUEUE_CONNECTION=database, SESSION_DRIVER=file, CACHE_STORE=file, SESSION_SECURE_COOKIE=true
- PLATFORM_ADMIN_EMAILS (comma-separated verified email addresses; only these accounts can access `/platform`)

Platform administrators must enroll in authenticator-based MFA before accessing any authenticated application route. The TOTP secret is encrypted with `APP_KEY`; recovery codes are displayed once and stored only as keyed hashes. During the first verified admin login, complete enrollment, store recovery codes in an approved secure location, and test a recovery code before go-live. Back up `APP_KEY` securely and never rotate it casually: losing it makes encrypted MFA and tenant integration secrets unreadable. MFA enrollment and challenge routes are rate-limited; no third-party MFA service or paid dependency is required.
- META_APP_ID, META_APP_SECRET, META_WEBHOOK_VERIFY_TOKEN, META_GRAPH_API_VERSION, META_APPOINTMENT_REMINDER_TEMPLATE, META_APPOINTMENT_REMINDER_LANGUAGE
- MAIL_MAILER, MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM_ADDRESS, MAIL_FROM_NAME (configure a working SMTP transport before enabling password recovery in production)
- GROQ_API_KEY, GROQ_MODEL
- GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET, GOOGLE_REDIRECT_URI (must exactly match the registered Google OAuth redirect URI)

Never commit real values. Keep `.env` outside the public web root and ensure the public document root points to Laravel's `public/` directory.

## 7. Build and deployment sequence

The Hostinger package workflow assembles the complete `public_html/` tree, installs production Composer dependencies, compiles the frontend, and creates a ZIP. It is on-demand only: it runs when `.github/hostinger-package-request.txt` changes on `main` or after manual `workflow_dispatch`. Update the marker only when the owner explicitly requests a fresh ZIP. Ordinary code commits and PR updates do not create package artifacts.

The generated package includes `vendor/`, `public/build/`, Laravel runtime files, root and public `.htaccess` rules, and a placeholder-only `.env`. It excludes development dependencies, tests, local environment files, Node modules, and repository documentation. The archive is an upload package only; the workflow does not connect to Hostinger or Neon, run migrations, deploy files, or send provider traffic.

The owner uploads/extracts the requested fresh archive into `public_html/` manually. Runtime configuration, key generation, database migration approval, scheduler/queue cron configuration, and live provider acceptance are separate post-upload steps. Never treat a successful ZIP build as a successful deployment.

## 8. Cron-backed queue processing

The initial shared-hosting strategy is a database queue, not a persistent daemon. After queue jobs are introduced and the worker command has been tested, configure a Hostinger cron job to run a bounded worker invocation at the supported cadence. Laravel's scheduler expires temporary appointment holds and dispatches due appointment reminders once per minute. Proposed command:

```bash
cd /home/ACCOUNT/domains/DOMAIN/public_html/APP_ROOT && php artisan queue:work database --stop-when-empty --max-time=20 --tries=3 --sleep=1 --timeout=45
```

Replace the path with the real application path. The command must run outside the public directory. Confirm PHP CLI path, cron cadence, process limits, and logs in hPanel. Do not configure this cron until the application is deployed and queue migrations have succeeded.

Configure Laravel's scheduler with a separate cron entry (after confirming the real application path and PHP CLI binary):

```bash
* * * * * cd /home/ACCOUNT/domains/DOMAIN/public_html/APP_ROOT && php artisan schedule:run >> /dev/null 2>&1
```

This runs the scheduled `appointments:reconcile-calendar-pending`, `appointments:expire-holds`, `appointments:dispatch-reminders`, `messages:reconcile-stale-outbound`, `messages:dispatch-pending`, `orders:dispatch-status-notifications`, `orders:reconcile-stale-status-notifications`, `restaurant-reservations:reconcile-stale-processing`, and `platform:send-operational-alerts` tasks. Subscription renewal reconciliation (`billing:process-subscriptions`) runs every five minutes: it issues manual renewal invoices seven days before the billing anniversary, keeps paid access through the period end, and transitions expired unpaid subscriptions to past due. Daily jobs include token refresh, AI usage pruning, retention and customer-deletion processing. The scheduler also runs `webhooks:reconcile-stale-processing` as defensive cleanup for legacy/orphaned rows; the current webhook handler processes each event atomically, so a crash before commit rolls its state back rather than leaving a durable `processing` row. The queue worker and scheduler are separate concerns; both need monitoring and bounded execution. Verify the registered schedule with `php artisan schedule:list` after deployment and confirm the Hostinger cron actually invokes `schedule:run` every minute. Reminder jobs use free-form text only for other in-window workflows; appointment reminders use the configured approved Meta template even outside the 24-hour customer-service window. Set `META_APPOINTMENT_REMINDER_TEMPLATE` and `META_APPOINTMENT_REMINDER_LANGUAGE` to the exact synced approved template. The current reminder mapper expects exactly two sequential BODY variables: `{{1}}` = service name and `{{2}}` = appointment date/time in the business timezone. If the approved template is unavailable or does not match, the reminder is safely held rather than sending an unapproved/free-form message. The 20-second limit is a starting value to validate, not a guaranteed Hostinger allowance.

### Outbound WhatsApp delivery outbox

Outbound text and approved-template messages are persisted in the tenant-scoped `messages` table with `delivery_status=pending` inside the application transaction. The transaction commits before `DeliverWhatsAppMessage` contacts Meta. The delivery job claims the row atomically as `sending`, runs once (`$tries=1`, job timeout 30 seconds), and records `sent`, `failed`, or `unknown`. A known provider rejection is failed; a connection/ambiguous provider outcome is unknown. Unknown messages are deliberately not resent automatically because Meta may already have accepted them.

The minute scheduler also recovers pending outbox rows older than five minutes if queue dispatch was interrupted, and changes `sending` rows older than ten minutes to `unknown` after a worker crash. Duplicate queue jobs are safe: only a row still in `pending` can be claimed for a provider request. Reminder delivery status is finalized by the same worker. This reduces transaction lock duration and protects against duplicate sends, but it does not provide provider-side exactly-once guarantees; unknown outcomes still require webhook evidence or operator reconciliation.

For the database queue, keep `retry_after` at 90 seconds and worker `--timeout` below that (45 seconds here); the WhatsApp delivery job itself has a 30-second timeout and one attempt. Verify Hostinger CLI/cron process limits before using these values in production.

## 9. Go-live acceptance checklist

Use the evidence-based [Go-live checklist](GO-LIVE-CHECKLIST.md) as the release record. Do not mark a gate complete from a passing CI run alone: attach sanitized command output, provider test evidence, timestamps, and the responsible operator. The checklist separates repository/CI evidence from live account and hosting acceptance.

## 10. Rollback and recovery

- Back up database before schema changes.
- Use backward-compatible migrations where possible.
- Keep a known-good deployment artifact or Git commit.
- Do not roll back migrations destructively without a tested data plan.
- If queue processing fails, leave durable events/jobs persisted and pause retries safely.
- If Meta/Google credentials are revoked, mark integration unhealthy and notify tenant admins without leaking credentials.

