# Production Go-Live Checklist

This is an evidence-based release gate for the Hostinger Business + Neon PostgreSQL deployment. A checked item must have a dated evidence record; a passing GitHub Actions run alone does not prove a live provider or hosting environment works.

## Release decision

- Release candidate commit: `<record exact main SHA>`
- Environment: `staging` / `production`
- Test window (UTC): `<start> — <end>`
- Operator / reviewer: `<names>`
- Decision: `NOT READY` until every mandatory gate below is accepted.
- Production deployment authorization: must be explicitly granted by the owner. This checklist does not authorize deployment.

## 1. Repository and CI

- [ ] `main` contains the reviewed release commit; `work` is synchronized to it.
- [ ] No unintended open pull requests or temporary working branches remain.
- [ ] Full CI is green on the exact release commit: SQLite and PostgreSQL 16 feature suites, migration rollback/replay on both, Composer validation/audit, npm production audit, `npm ci`, Vite production build, and route-chunk guard.
- [ ] Dependency lockfiles are committed and clean locked installs succeed.
- [ ] Review the release diff for secrets, debug code, test-only bypasses, and unexpected generated files.
- Evidence: PR URL, merge SHA, Actions run URL, and reviewed diff.

## 2. Neon PostgreSQL

Perform against a non-production/staging Neon branch first, then repeat the connection checks against the intended production database.

- [ ] Create a least-privilege application role; do not use the Neon owner/admin role for runtime traffic.
- [ ] Store the connection string only in the hosting secret/environment manager. Never paste it into tickets, chat, logs, screenshots, or Git.
- [ ] Confirm `DB_CONNECTION=pgsql`, `DB_URL` is set, and `DB_SSLMODE=require` (or a stricter verified mode).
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
- [ ] Confirm application code is outside the public document root and only Laravel's `public/` directory is web-accessible.
- [ ] Confirm `.env` is outside public access, permissions are restrictive, and `APP_KEY` is stable and backed up securely.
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

## Current known state (2026-11-26)

- Repository-level CI and SQLite/PostgreSQL 16 migration rollback/replay verification are implemented; latest merged main commit `cf1b0ef5e2619aebc2cb1cd13051584ffee0a8a5` (PR #63) records the PR #62 exact post-merge CI evidence. PR #63 head CI [run 45759112244](https://github.com/actions/runs/45759112244) passed the full pipeline, including SQLite and PostgreSQL 16 suites, migration rollback/replay, dependency audits, frontend production build and route-chunk verification. This is PR-head CI evidence; a separate workflow run on the squash-merge commit has not been confirmed.
- Cross-tenant authorization and foreign-ID mutation regression coverage has passed CI.
- PostgreSQL 16 multi-process regression coverage now includes concurrent outbox dispatch lease claims (PR #56), competing appointment-slot holds (PR #58), and two distinct first-contact webhook events from one previously unknown sender (PR #59). The first-contact test verifies one customer, one conversation and two messages after the race; it does not simulate live Meta traffic.
- Production readiness endpoint and strict configuration preflight command exist.
- AI supports a strict read-only business-tool allowlist including appointment availability; outbound reply race guards are regression-tested. Groq telemetry excludes prompts/completions; shared 429 cooldown honors integer-second and HTTP-date provider `Retry-After` values when valid and remains bounded to one hour. Tenant-scoped usage metadata, workspace/platform dashboards, configurable atomic daily request and token quotas, seven-day provider success/latency indicators, configurable dashboard-only threshold alerts (all five conditions covered by regression tests), accurate available/unreserved queue-age measurement and bounded retention are implemented. Groq 429 cooldown respects both integer-second and HTTP-date `Retry-After` values. Daily request and token caps remain disabled by default until an operator configures an appropriate value. Urdu and Roman Urdu deterministic intent coverage includes pricing, services, hours and configured contact facts.
- Calendar OAuth errors and calendar-list loading failures are surfaced safely in the settings UI. Staff notification preferences cover database notifications and configurable email channels.
- Actual Neon connectivity/TLS, Hostinger plan/runtime/cron, live Meta and Google acceptance, production-like load/abuse testing, browser profiling, backup/restore drill and production deployment have **not** been verified by this checklist. PR #57's k6 staging smoke and throttle scripts are committed but have not been run against a supplied staging environment. Dashboard alerts are indicators only; operator paging/escalation and automatic recovery remain unimplemented.
- No production deployment is authorized by this document.


## Current branch checkpoint (2026-12-07)

- Active implementation branch: `feature/client-owned-integrations-onboarding-pricing`.
- Latest verified feature-branch commit: `a5dee86b41676d06c5b9799d215ba6ac7fc71089`; full CI [run #2028](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/47696285656) passed.
- SQLite: 456 passed / 5 skipped (2,691 assertions). PostgreSQL 16: 460 passed / 1 skipped (2,724 assertions).
- Both database migration rollback/replay checks passed. npm audit reported 0 vulnerabilities; Composer audit reported no advisories; Vite production build passed; 36 lazy-loaded Inertia page chunks were verified.
- Public assisted-onboarding creation, Platform Owner package-catalog edits and Platform Owner assisted-request updates now write transactional domain audit events. Metadata excludes contact email, phone and internal-note content; admin changes include before/after status or price metadata.
- This is feature-branch CI evidence only. The feature branch remains unmerged; repository comparison reports it has diverged from and is behind `main`. Reconcile branch history before a release PR; no merge or production deployment is authorized or performed.
- Junction Systems internal tenant has not been provisioned. Provisioning requires explicit owner confirmation and deliberate Platform Owner action.
- Live Neon/Hostinger checks, cron/queue rehearsal, Meta Tech Provider/Embedded Signup approval and real-account acceptance, Google OAuth live acceptance, backup/restore drill, load/abuse testing, browser accessibility/performance review, legal review of Terms/Privacy, and a Hostinger ZIP built from the reviewed release commit remain outstanding.

## Business vertical acceptance (mandatory)

Review `docs/BUSINESS-VERTICAL-SCENARIO-MATRIX.md` before any release. A service-provider happy path is not sufficient evidence for a multi-business platform.

- [ ] Registration explicitly requires one supported business type: retail, salon/beauty, restaurant/food, professional services, or clinic/healthcare.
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

