# Production Go-Live Checklist

This is an evidence-based release gate for the Hostinger Business + Neon PostgreSQL deployment. A checked item must have a dated evidence record; a passing GitHub Actions run alone does not prove a live provider or hosting environment works.

## Release decision

- Release candidate: PR #70, head branch `release/core-checkout-integrated` (record the exact head SHA from the PR before each acceptance run).
- Environment: `staging` / `production`
- Test window (UTC): `<start> — <end>`
- Operator / reviewer: `<names>`
- Decision: `NOT READY` until every mandatory gate below is accepted.
- Production deployment authorization: must be explicitly granted by the owner. This checklist does not authorize deployment.

## 1. Repository and CI

- [ ] PR #70 is open, draft, targets `main`, and points from `release/core-checkout-integrated`; do not merge it without the owner's explicit approval.
- [ ] Only the intended branches `main` and `release/core-checkout-integrated` remain; obsolete branches are handled by the owner.
- [ ] Full CI is green on the exact current PR head SHA: SQLite and PostgreSQL 16 feature suites, migration rollback/replay on both, Composer validation/audit, npm production audit, `npm ci`, Vite production build, and route-chunk guard.
- [ ] Dependency lockfiles are committed and clean locked installs succeed.
- [ ] Review the release diff for secrets, debug code, test-only bypasses, and unexpected generated files.
- [ ] Hostinger ZIP generation is manual/on-demand only; no ZIP is generated on every code commit. Build it only after the owner requests a fresh package.
- Evidence: PR #70 URL, exact head SHA, Actions run URLs, and reviewed diff.

## 2. Neon PostgreSQL

Perform against a non-production/staging Neon branch first, then repeat the connection checks against the intended production database.

- [ ] Create a least-privilege application role; do not use the Neon owner/admin role for runtime traffic.
- [ ] Store the connection string only in the hosting secret/environment manager. Never paste it into tickets, chat, logs, screenshots, or Git.
- [ ] Confirm `DB_CONNECTION=pgsql` and `DB_SSLMODE=require`. Use either a complete `DB_URL` connection URI or the explicit `DB_HOST` / `DB_PORT` / `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` fields; do not leave conflicting values in both forms.
- [ ] From the actual Hostinger runtime, verify DNS/network connectivity and TLS-authenticated database access using the application configuration.
- [ ] Run `php artisan migrate:status`; review pending migrations before applying any.
- [ ] Take a database backup/snapshot before migration; run `php artisan migrate --force` only after approval and record output.
- [ ] Verify required tables, indexes, foreign keys, queue tables, and failed-job storage.
- [ ] Exercise create/read/update/delete on a disposable tenant and verify tenant-scoped records cannot be read across tenants.
- [ ] Confirm connection limits, pooler/direct endpoint choice, statement timeout and Neon compute suspend/resume behavior meet expected traffic.
- Evidence: sanitized connectivity result, migration status/output, schema verification, backup identifier, and test tenant cleanup record. Do not record credentials.

## 3. Hostinger runtime

- [ ] Confirm the exact hosting plan, PHP CLI version (8.3+), PHP-FPM version, memory/time limits, process limits, disk quota, inode quota and cron frequency.
- [ ] Confirm required PHP extensions: `pdo_pgsql`, `curl`, `openssl`, `mbstring`, `xml`, `ctype`, `fileinfo`, `tokenizer`, `bcmath`, `intl` if required by locale behavior.
- [ ] For the supplied Hostinger ZIP layout, keep the domain document root at `public_html/`; the root `.htaccess` internally rewrites requests into Laravel's `public/` directory. Do not change the document root to `public_html/public`.
- [ ] Confirm the root rewrite and `public/.htaccess` are active; direct requests to `/public/...`, `/.env`, application source, `vendor/`, `storage/` internals and configuration files must not expose private content.
- [ ] Confirm `.env` is not directly reachable over HTTP, permissions are restrictive, and `APP_KEY` is stable and backed up securely.
- [ ] Confirm `APP_ENV=production`, `APP_DEBUG=false`, HTTPS `APP_URL`, secure session cookies, persistent session/cache drivers, and SMTP configuration.
- [ ] Run `php artisan platform:preflight --strict` from the deployed application directory. Resolve every warning; do not paste environment values into the evidence.
- [ ] Run `php artisan route:list`, `php artisan schedule:list`, and `php artisan about`; verify expected routes, scheduled tasks and runtime configuration.
- [ ] Verify storage and `bootstrap/cache` are writable by the correct runtime user, without making the whole application writable.
- [ ] Verify HTTPS certificate, redirect behavior, canonical host, webhook route reachability, and application error pages.
- Evidence: sanitized command outputs, PHP/extension inventory, hPanel cron configuration screenshots with secrets hidden, and document-root verification.

## 4. Scheduler and database queue

The shared-hosting model uses a bounded cron worker plus Laravel scheduler. They are separate responsibilities.

- [ ] Configure the bounded worker only after migrations and queue storage are verified:
  `php artisan queue:work database --stop-when-empty --max-time=20 --tries=3 --sleep=1 --timeout=45`
- [ ] Configure scheduler invocation once per minute:
  `php artisan schedule:run`
- [ ] Confirm the real PHP CLI binary and application path; do not copy example paths literally.
- [ ] Confirm `retry_after` exceeds worker timeout and the WhatsApp delivery job timeout remains below `retry_after`.
- [ ] Confirm scheduler overlap locks work with the configured cache store; do not use the array cache in production.
- [ ] Verify queue jobs are consumed, failed jobs are visible, and the platform operations dashboard reports queue age/failures.
- [ ] Test worker termination and stale-job recovery in staging. Verify unknown outbound delivery is not blindly resent.
- [ ] Measure cron execution duration and backlog under expected load; confirm Hostinger process limits do not terminate jobs unexpectedly.
- Evidence: cron schedule, `schedule:list`, worker logs with sensitive payloads removed, queue dashboard snapshot, and recovery test record.

## 5. Meta WhatsApp Cloud API

Use a Meta test app/number first. Production onboarding is a separate approval gate.

- [ ] Confirm Meta app ID, app secret, webhook verify token and Graph API version are configured in the secret manager.
- [ ] Verify webhook subscription and challenge verification on the deployed HTTPS endpoint.
- [ ] Send a signed test webhook and verify invalid signatures are rejected.
- [ ] Replay the same event and verify idempotency: one customer/conversation/message side effect.
- [ ] Verify inbound text/media events are persisted before acknowledgement and processed asynchronously.
- [ ] Send an in-window test message and an approved-template test message; confirm provider response and delivery-status webhook correlation.
- [ ] Verify 24-hour policy enforcement and that unapproved templates/free-form messages are blocked outside the customer-service window.
- [ ] Test provider timeout/ambiguous acceptance; verify status becomes unknown and automatic resend is blocked.
- [ ] Confirm access tokens and app secrets are encrypted at rest and never appear in logs or UI.
- [ ] Confirm Meta business verification, phone-number registration, display-name approval, messaging limits and production access are complete before real customer onboarding.
- Evidence: sanitized webhook/send test IDs, Meta dashboard status, approved template name/language, and delivery callback evidence.

## 6. Google Calendar

- [ ] Configure OAuth client ID/secret and exact HTTPS redirect URI.
- [ ] Confirm consent screen, scopes and publishing/test-user configuration match intended rollout.
- [ ] Complete OAuth with a dedicated test account; verify state/PKCE and tenant binding.
- [ ] Verify token refresh, revocation, calendar listing and writable-calendar selection.
- [ ] Create, update, cancel and reconcile a test appointment; verify deterministic event identity prevents duplicate events.
- [ ] Simulate provider timeout/ambiguous event creation and confirm reconciliation does not create a duplicate.
- [ ] Verify each tenant/staff mapping uses only its own encrypted credentials and calendar.
- Evidence: sanitized OAuth test result, event IDs, callback result and tenant-isolation test record.

## 7. Application security and privacy

- [ ] Confirm platform admin allowlist contains only verified intended accounts.
- [ ] Verify every allowlisted platform administrator has completed TOTP enrollment; test that unverified sessions are challenged on all authenticated web routes.
- [ ] Verify authenticator code replay is rejected, recovery codes are one-time, recovery codes are stored securely, and `APP_KEY` backup/restore preserves encrypted MFA secrets.
- [ ] Verify tenant isolation for business admin and staff roles; include cross-tenant foreign-ID read/update/delete attempts.
- [ ] Verify CSRF/session protections, rate limits, security headers and webhook signature validation.
- [ ] Confirm audit logs do not store access tokens, message bodies unnecessarily, secrets, or full provider payloads.
- [ ] Confirm retention/deletion expectations for messages, customer data, audit events and backups.
- [ ] Review dependency audit findings and document accepted exceptions with expiry dates.
- [ ] Complete a focused penetration/abuse review of authentication, tenant switching, webhooks, booking races, exports and admin endpoints.
- Evidence: test run URLs, security review record, and approved exception register.

## 8. Performance, reliability and accessibility

- [ ] Define expected tenant count, concurrent users, inbound message rate, booking rate and response-time targets.
- [ ] Run load tests against staging with production-like PostgreSQL and cron/worker limits.
- [ ] Measure API latency, queue age, scheduler duration, database connections, memory, CPU and frontend page performance.
- [ ] Test rate-limit behavior and provider throttling/backoff.
- [ ] Test mobile layouts, keyboard navigation, form validation, empty/error/loading states and major business workflows in supported browsers.
- [ ] Confirm alerting/monitoring exists for 5xx spikes, failed jobs, stale queue backlog, webhook failures, Meta/Google auth failures, storage exhaustion and backup failures.
- Evidence: test plan, results, target-vs-actual metrics, and resolved issue list.

## 9. Backup, restore and rollback

- [ ] Confirm automated Neon backups/PITR retention and document who can restore them.
- [ ] Perform a restore drill into an isolated database; verify migrations and representative tenant records.
- [ ] Verify uploaded files/storage backups separately if the application stores user files.
- [ ] Record the known-good application commit and deployment artifact.
- [ ] Rehearse rollback of application code and a backward-compatible migration strategy; do not assume destructive migrations can be reversed safely.
- [ ] Define incident owner, escalation channel, customer communication and data-loss decision process.
- Evidence: backup/snapshot ID, restore timestamp, validation queries, rollback rehearsal and named owner.

## 10. Controlled release and post-release checks

- [ ] Owner explicitly approves production deployment and the chosen maintenance window.
- [ ] Announce the change and pause onboarding if the release requires it.
- [ ] Deploy the exact reviewed commit; do not deploy an unreviewed working tree.
- [ ] Run migrations only after backup and approval.
- [ ] Run smoke checks for login, workspace switching, business settings, inbox, WhatsApp webhook, outbound test, booking, Calendar, queue and admin dashboard.
- [ ] Monitor logs, queue, provider delivery callbacks, database connections and error rates during the agreed observation window.
- [ ] Confirm backup completion after release and record final release SHA.
- [ ] If any critical check fails, stop onboarding and follow the rollback/incident plan.

## Current release-candidate checkpoint (2026-12-18)

- Active release branch: `release/core-checkout-integrated`; PR #70 targets `main` and remains **open + draft**. It has not been merged. The owner retains control of merge and production authorization.
- The repository currently contains only `main` and `release/core-checkout-integrated`. Branch deletion is owner-operated; the assistant does not delete branches.
- CI release evidence is dynamic: use [PR #70 checks](https://github.com/haseeb1984/whatsapp-business-platform/pull/70/checks), record the exact current PR head SHA and matching green run URL for each release review, and never rely on a run from an older SHA. The full pipeline covers SQLite and PostgreSQL 16 feature suites, migration rollback/replay on both engines, Composer validation/install/audit, npm locked install and production audit, Vite build, lazy-loaded route chunks, and Hostinger package security/workflow guards.
- At that checkpoint, the Hostinger package workflow [run #447](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/50143657004) succeeded and produced a 7,315,610-byte artifact. This is historical artifact evidence only; it is not the fresh ZIP for a later release commit.
- Hostinger ZIP generation is explicitly on-demand: only a change to `.github/hostinger-package-request.txt` on `release/core-checkout-integrated` or manual `workflow_dispatch` may build it. Ordinary code pushes and PR updates must not build a ZIP. Update the marker only after the owner requests a fresh archive, with the latest reviewed branch head recorded.
- The package layout is intentionally `public_html/` as the document root, with root `.htaccess` internally routing requests to `public/`. The application root, `vendor/`, `storage/`, and placeholder-only `.env` remain in `public_html/`; rewrite protection and private-file checks are mandatory.
- The Hostinger environment sample uses the direct Neon endpoint because project metadata showed pooling disabled. It requires PDO_PGSQL linked against libpq 14+ for Neon TLS SNI. This repository-side configuration does not prove the actual Hostinger PHP client or Neon connection.
- CI does not prove live Hostinger PHP/PDO behavior, Neon connectivity/migrations, cron execution, Meta webhook/send acceptance, Google OAuth/Calendar, tenant SMTP, backup/restore, real browser accessibility/performance, or production-like load/abuse behavior. These remain separate post-deployment acceptance gates.

- Latest code-side evidence (2026-12-18): current code-bearing PR head `21084debbc068399f4ac96ce2faf2301962c9352`; matching CI [run #2979](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/50295338251) succeeded. SQLite suite: 616 passed, 5 skipped, 3,808 assertions. PostgreSQL 16 suite: 620 passed, 1 skipped, 3,841 assertions. Migration rollback/replay, frontend build, route-chunk checks and Composer/npm audits also passed. Billing now issues renewal invoices seven days before the anniversary, reconciles every five minutes, preserves access until period end, voids unpaid renewal invoices on cancellation, blocks cancellation while payment proof is pending, and permits immediate cancellation when past due. The tenant billing page explains the renewal deadline and past-due actions. Regression coverage also verifies internal-workspace provisioning audit events and tenant billing-response privacy. This is code/CI evidence only; it does not change any unchecked live-environment gate above.

- Dashboard threshold evaluation and email notification dispatch are implemented; external on-call paging/escalation and automatic remediation are not claimed as complete.
- No production deployment, production database mutation, provider traffic, paid service activation, or PR merge is authorized by this checklist.

## Business vertical acceptance (mandatory)

Review `docs/BUSINESS-VERTICAL-SCENARIO-MATRIX.md` before any release. A service-provider happy path is not sufficient evidence for a multi-business platform.

- [ ] Public registration and business-type changes expose only retail, salon/beauty, restaurant/food, and professional services. Clinic/healthcare onboarding is blocked until separate privacy, retention and clinical-safety review is accepted; existing clinic records remain restricted.
- [ ] Verify each vertical's dashboard/navigation and server-side route access; irrelevant workflows must be unavailable, not merely hidden.
- [ ] Execute the vertical's primary customer journey and its invalid-input, cancellation, idempotency, concurrency, tenant-isolation, provider-failure and human-handover cases.
- [ ] Verify business-local opening hours, one-time closures, annual recurring holidays, multiple same-date holiday records and special-hours precedence.
- [ ] Verify business and staff weekly schedules support split intervals and overnight carry-over, reject same-day/cross-day overlaps, and appointment slots intersect every business/staff window plus date-specific exceptions.
- [ ] Verify retail and restaurant commerce independently; test configured delivery zones, most-specific keyword matching, ambiguous/out-of-area rejection, minimum-order rules, delivery fee snapshots, stale-quote refusal and the manual-confirmation path when no zones are configured. Keyword matching is not geocoding or postal-code validation.
- [ ] Verify an unconfigured delivery fee is visibly flagged on the order dashboard; authorized staff can confirm it once only for eligible orders, total is recomputed from subtotal plus fee, and the customer receives the updated amount when a WhatsApp service window is available.
- [ ] Verify retail product variant creation/editing, WhatsApp variant selection, variant price snapshots, inactive/repriced variant refusal and order dashboard snapshots. Explicitly disclose shared parent-product stock and the one-variant-per-product cart-line limitation.
- [ ] Verify restaurant flat add-on selection, invalid option rejection, modifier/base-price snapshot totals, stale-price refusal, pickup versus delivery, order-history snapshots, allergen notes and staff escalation for allergy questions. Verify tenant-configured default seating duration (30–360 minutes) is used by slot suggestions and saved reservation end times. Verify restaurant menu prep estimates (1–1440 minutes) are snapshotted on order items, produce a tenant-timezone estimated ready time based on the longest configured item, and are clearly labelled as estimates rather than guarantees. Explicitly disclose unsupported sizes/variants, grouped modifier rules, per-modifier stock, structured dietary filters, verified cross-contact controls, table capacity, kitchen integration and automated refunds.
- [ ] Verify salon and professional-services booking independently; do not treat generic appointment tests as proof of quotations, resources/chairs, deposits or walk-ins.
- [ ] Verify clinic staff can only access assigned patient conversations, appointments and patient-picker entries; managers/admins have documented supervisory access.
- [ ] Clinic remains disabled for production onboarding until sensitive-data minimization, privacy-specific role access/retention and clinical safety boundaries are independently reviewed and accepted.
- [ ] Record a separate readiness decision for every vertical. Any unimplemented mandatory workflow or missing evidence keeps that vertical NOT READY.
- Evidence: vertical matrix, per-vertical test report, route authorization tests, provider sandbox evidence and security/privacy review.

