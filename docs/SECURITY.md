# Security and Privacy Baseline

## 1. Authentication and authorization

- Use Laravel's supported authentication/session protections. Initial email/password registration, login/logout, password reset and signed email verification are implemented; the current automated CI suite passes.
- Enforce RBAC on every backend action; frontend visibility is not authorization.
- Scope business roles to tenant membership. The request tenant context now carries the verified membership role, and role-restricted middleware protects business profile, weekly hours, holidays, services, staff, staff working hours/date exceptions, booking policies, FAQs, WhatsApp connections, Google Calendar connection/mapping, conversation inbox/handover actions and appointment availability/hold/Calendar lifecycle endpoints. Continue applying it to every future module route.
- Protect platform administration with separate privileged permissions and audit logging.
- Rate-limit login, registration, password reset, email-verification resend, public readiness checks, outbound replies/notes, booking holds and Calendar operations. WhatsApp connection create/update/delete, Calendar disconnect/mapping changes, appointment cancellation, and conversation handover/assignment/close/reopen mutations also have route-level throttles; keep new provider calls and state-changing endpoints rate-limited.
- Use secure, HTTP-only, SameSite cookies and HTTPS in production. `SESSION_SECURE_COOKIE` now defaults to `true` when `APP_ENV=production` (explicit environment override remains possible); keep it enabled behind the production HTTPS endpoint. Browser responses also receive `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: strict-origin-when-cross-origin`, and a restrictive `Permissions-Policy`. HSTS is emitted only for secure requests in production; proxy/TLS behavior must be verified during Hostinger deployment.

## 2. Tenant isolation

- Resolve tenant from authenticated membership or verified WhatsApp/Calendar integration ownership. Current web dashboard tenancy is resolved from the authenticated user's active membership; WhatsApp webhook events now resolve a configured active phone_number_id to its tenant; unknown/disabled connections are quarantined. Google Calendar OAuth connections are tenant-scoped and Calendar service calls resolve the connection through the active tenant context.
- Never trust client-supplied tenant identifiers.
- Scope all reads, writes, exports, jobs, and integration calls. A `BelongsToTenant` Eloquent concern provides a fail-closed tenant global scope, context-derived tenant assignment, tenant ID immutability for model saves, and a custom builder that blocks unsafe bulk Eloquent mutations for opted-in models. The tenant-owned model inventory includes `BusinessProfile`, `BusinessHour`, `BusinessHoliday`, `Service`, `Staff`, `StaffService`, `StaffWorkingHour`, `StaffAvailabilityException`, `BookingPolicy`, `Faq`, `WhatsAppConnection`, `WhatsAppTemplate`, `GoogleCalendarConnection`, `Customer`, `Conversation`, `ConversationNote`, `Message`, `Appointment`, `AppointmentEvent`, `AppointmentReminder`, `AppointmentReschedule`, `ConversationBookingSession`, `CommerceOrderSession`, `CommerceOrderSessionItem`, `Order`, `OrderItem`, `OrderStatusNotification`, `Product`, `RestaurantReservation`, `RestaurantReservationNotification`, `RestaurantReservationSession`, `RestaurantTable`, `InventoryMovement`, `DataRetentionHold`, `CustomerDeletionRequest`, `ProfessionalServiceLead`, and `ProfessionalServiceProposal`. A model-inventory regression test asserts this contract for every listed business-owned model. `AuditEvent` and `WebhookEvent` remain platform-level records by design; billing/subscription administration and support-access grants also remain platform-managed and must use explicit tenant authorization in their controllers and services. Cross-entity relationships use composite tenant-aware foreign keys, including staff/service assignments and working hours, customer/conversation ownership, conversation/message/reply ownership, appointment customer/service/staff ownership, reminder and reschedule ownership, booking-session references, professional-service lead/conversation and proposal/lead ownership, and WhatsApp template/connection ownership.
- Use composite foreign keys and unique constraints to prevent cross-tenant references.
- Add automated tests proving cross-tenant access is denied. The tenant-owned model contract now has tests for read/update/delete isolation, tenant ID assignment/tampering, and missing-context failure. Request middleware now restores/clears the tenant context in `finally`, and workspace selection/login exclude suspended tenants. A `TenantContext::runForTenant()` helper now provides explicit tenant scoping for background work and restores the previous context; tests cover restoration and suspended-tenant rejection. ResolveTenant also redirects unverified users before tenant resolution and runs before tenant-scoped route model binding. All 22 current business-owned models are covered by the inventory regression test; queued-job isolation now covers FAQ replies, booking replies, reminders, Calendar sync, reschedule reconciliation and Meta webhook processing, including previous-context restoration. PR #19 expanded staff-role denial coverage across weekly hours, holidays, services, staff CRUD and working-hours routes, FAQ read/update/delete, WhatsApp connection update/verify/template-sync/delete and Calendar disconnect. This matrix passed full CI [run 45299514301](https://github.com/actions/runs/45299514301) and post-merge main CI [run 45299692443](https://github.com/actions/runs/45299692443). Earlier foreign-ID tests separately cover FAQ, inbox, appointments, staff, availability exceptions, services, holidays, WhatsApp connections and Calendar staff mapping. Continue adding equivalent role-denial and foreign-ID tests for future routes; these are distinct authorization/isolation guarantees. Denied inbox mutations are audited under the active tenant without creating audit records against the foreign tenant. Profile, weekly-hours, holiday, service, staff, staff-working-hours and FAQ feature tests cover tenant separation, cross-tenant service assignment rejection and staff denial, and the merged tenant-isolation regression suite is included in [CI run 45240511706](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/45240511706), which passed on SQLite and PostgreSQL 16 with full migration rollback/replay, Composer/npm production dependency audits and Vite production build. Subsequent merged coverage extends this to foreign booking IDs, cross-workspace Google OAuth callback rejection, Calendar disconnect/list credential isolation, and CSV formula neutralization. CI actions are pinned to immutable commit SHAs, the PostgreSQL service image is digest-pinned, and workflow token permissions are read-only. Database-negative tests cover cross-tenant customer/conversation, staff/service, message/conversation and message-reply references. Queued-job regression tests cover FAQ replies, appointment reminders, booking conversation replies, Calendar sync, reschedule reconciliation and Meta webhooks: a job carrying Tenant B's ID cannot read or process Tenant A's records, and tenant context is restored/cleared after processing. Actual Neon connection/migration rehearsal remains pending. The PostgreSQL CI service verifies engine compatibility; an actual Neon connection/migration rehearsal remains pending.
- Platform staff cross-tenant access is restricted to verified, allowlisted platform administrators with platform MFA. Platform-wide dashboard, billing, assisted-onboarding, support-access, internal-workspace, onboarding-package, and subscription-plan reads are recorded as platform-level audit events (no tenant ID and no response payload). Regression coverage verifies the privileged read audit contract; continue adding tests when new platform-wide read routes are introduced.


## Temporary assisted support access

- Tenant business administrators may request a time-limited support window with a required purpose, a fixed allowlist of scopes, and a duration of 1–4 hours. A platform owner must approve or reject; the requester must still be an active business administrator and the tenant must still be active at approval time.
- Tenant administrators and platform owners can revoke an approved grant. Approval is not impersonation and does not grant unrestricted tenant access.
- The current platform-owner diagnostics page is read-only and returns only the fields/aggregate counts for explicitly approved scopes. It must never return customer messages, customer personal records, credentials, access/refresh tokens, or permit data mutation.
- Every request, decision, revocation and diagnostics view is audited. Diagnostics requests fail closed when the grant is expired, revoked, not approved, or the tenant is inactive. Keep this as a separate, narrow capability; do not use the support grant as a bypass around normal tenant RBAC.
- Regression tests must cover unauthorized roles, cross-tenant grant IDs, expiry, revocation, scope minimization, audit events and secret/PII non-disclosure. Any future diagnostic field requires a documented purpose and an explicit scope/test before release.

## 3. Secrets and encryption

- Keep `.env`, Meta tokens, Meta app secret, Groq keys, Google OAuth secrets, and refresh tokens out of Git. WhatsApp and Google Calendar access/refresh tokens use Laravel encrypted casts and are never included in Inertia props. Google OAuth uses state + PKCE bound to the current tenant, user and short expiry window; callback validates verified account identity and granted scopes, rejects mismatches/replay, and disconnect attempts server-side token revocation.
- Encrypt integration credentials at rest using Laravel encryption or a dedicated key-management facility if approved.
- Keep APP_KEY stable and backed up securely; rotation requires a planned re-encryption procedure.
- Never return secret values to the browser.
- Redact Authorization headers, tokens, phone numbers where possible, and message content from logs.
- Use separate credentials for development, staging, and production.

## 3A. Tenant-owned provider credentials
- Groq API keys and SMTP credentials are tenant-owned secrets. Store them encrypted at rest, scope every read/write to the active tenant, and never include raw values in Inertia props, logs, audit payloads, exports, or platform-admin screens.
- Use a masked credential-presence/status response; allow replacement without revealing the stored secret. A failed validation must not overwrite a previously working credential.
- Build SMTP transports per tenant at send time. Never mutate the process-wide default mailer with tenant-controlled values; prevent tenant A credentials from being reused by tenant B in long-lived requests/jobs.
- AI provider selection must resolve credentials from the verified tenant context; fail closed when no tenant key is configured and do not silently fall back to a Junction Systems key.
- Assisted onboarding staff must use least-privilege, time-bounded access and must not retain plaintext credentials after configuration.
- Add cross-tenant tests for secret retrieval, provider routing, queued email, and AI jobs; add log-redaction tests.

## 4. Webhook security

- Meta webhook POST now verifies HMAC-SHA256 over the raw request body with constant-time comparison, enforces a 1 MiB payload limit, and rejects invalid signatures before parsing.
- Use constant-time signature comparison.
- Apply payload size limits and strict parsing.
- Persist encrypted webhook payloads before acknowledgement and deduplicate using a unique provider/event hash before side effects. Pending events dispatch a retryable database-queue job; it locks the event row and commits customer/conversation/message writes transactionally under the mapped tenant context. Message bodies, metadata, internal conversation notes and appointment event metadata are encrypted at rest. The grounded FAQ assistant retrieves only published FAQs under the active tenant context, validates Groq-selected IDs against that result set, and returns exact approved FAQ answer text rather than model-generated business claims. Outbound text sends require an active verified connection and an inbound message within the 24-hour customer service window. The sender checks `automation_state` (`AUTO_ACTIVE` for automation; `HUMAN_ACTIVE`/`WAITING_FOR_STAFF` for staff) while locking the conversation row through the provider call. Ambiguous timeouts and 5xx responses are recorded as `unknown` and are not blindly retried. Approved-template sending now validates approved status and sequential BODY parameters, persists provider message IDs, and supports appointment reminders outside the 24-hour window. Explicit dead-letter replay tooling remains pending.
- Quarantine unknown integration identifiers.
- Do not expose webhook verification secrets in responses or logs.

## 5. AI security

- Treat customer messages and knowledge documents as untrusted input.
- No unrestricted SQL, shell, network, or administrative tools for the model.
- Allowlist tools and validate all arguments server-side.
- Recheck tenant authorization for each tool invocation.
- Never place secrets or unrelated tenant records in model context.
- Validate generated answers against approved facts and operation results.

## 6. Data protection

- Collect only data needed to provide the service.
- Define retention periods for messages, webhook payloads, AI context, audit logs, and customer data.
- Provide a tenant offboarding process covering export, integration revocation, retention, and deletion.
- Restrict access to conversation content and staff notes. Conversation notes are tenant-scoped, encrypted, and only writable by the assigned user while the conversation is in `HUMAN_ACTIVE`.
- Back up database data and test restoration; a backup that has never been restored is not a verified recovery plan.

## 7. Reliability as a security property

- Idempotency for webhooks, outbound actions, bookings, and reminders. Appointment holds use a tenant-unique idempotency key and a tenant-row transaction lock before availability recheck; staff date exceptions and booking policies are tenant-scoped; Google OAuth tokens are encrypted and refreshed server-side; deterministic event IDs support safe lookup after ambiguous creates; ambiguous Calendar outcomes remain reserved pending reconciliation.
- Bounded retries with backoff; no infinite retry loops.
- Failed-job and integration error visibility.
- Database constraints for important invariants.
- Audit sensitive changes to business settings, credentials, staff permissions, and bookings.

## 8. Production launch checklist

- HTTPS enforced and HTTP redirected; production session cookies default to `Secure`, and baseline browser security headers are emitted. Verify HTTPS redirects, trusted proxy behavior and HSTS at the deployed Hostinger endpoint.
- Debug mode disabled.
- APP_KEY and all credentials unique and securely stored.
- Database TLS verified.
- Database user has least privilege practical for application operation.
- CSRF, session, CORS, and cookie settings reviewed.
- Meta signature verification tested with valid and invalid signatures.
- Tenant isolation tests pass.
- No secrets or sensitive payloads in logs or Git history.
- Backups and restore drill completed.
- Dependency and application security checks completed.
- Review and merge the generated Composer and npm lockfiles in [PR #6](https://github.com/haseeb1984/whatsapp-business-platform/pull/6), then verify CI/deployment consistently use `composer install` and `npm ci`. Both lockfiles are generated and the lockfile branch's full CI passed ([run 45245038911](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/45245038911)); they are not yet present on `main`.
- Incident and credential-rotation procedures documented.

## Latest verified regression checkpoint (2026-11-23)

Commit `0abf5ce3610f0dd9e315fdf065ec03887bfc6877` standardizes lock acquisition in the reminder template send path: read the reminder's appointment reference, lock the appointment row, then lock the reminder row. This aligns the sender with appointment lifecycle transactions and reduces lock-order inversion risk. It does not provide exactly-once delivery across an external Meta API call and a database failure; ambiguous provider outcomes must continue to be reconciled rather than blindly resent.

[CI run 45091124578](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/45090484856) passed 191 tests / 793 assertions on SQLite and PostgreSQL 16, full migration rollback/replay on both, Composer/npm production dependency audits, and the Vite production build. This is automated PostgreSQL 16 coverage, not a live Neon endpoint test.


## Previous verified regression checkpoint (superseded by the post-PR2 checkpoint below)

Commit `0587f2650ee8ff3ffdf307fc595fbf18ff2d04ee` introduces route-level lazy loading for Inertia pages. [CI run 45091124578](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/45091124578) passed 191 tests / 793 assertions on SQLite and PostgreSQL 16, full migration rollback/replay on both, Composer/npm production dependency audits, and the Vite production build. The main JavaScript chunk is now 445.86 kB (142.76 kB gzip), down from approximately 538 kB; browser-level performance profiling and live Neon/Hostinger checks remain pending.


## Post-PR2 concurrency regression verification (2026-11-23)

The PostgreSQL 16 CI run [45243247660](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/45243247660) passed with a dedicated multi-process webhook idempotency test. It starts two independent PHP workers against the same committed event, forces PostgreSQL row-lock contention using a test-only trigger, and verifies exactly one customer, conversation and inbound message plus a `processed` event state. This is automated CI evidence, not proof of live Neon configuration. PR #5 remains open and unmerged pending review.


## Dependency lockfile security checkpoint (2026-11-23)

The manual lockfile workflow [45244631505](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/45244631505) passed Composer validation/audit, npm production audit, clean installs and the Vite build. The workflow could not create the PR because the repository does not allow `GITHUB_TOKEN` to create pull requests; the lockfile branch push succeeded and [PR #6](https://github.com/haseeb1984/whatsapp-business-platform/pull/6) was opened separately. Its regular CI passed in [run 45245038911](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/45245038911). Keep the production reproducibility gate open until PR #6 is merged and locked installs are enabled.

## PHP dependency security baseline (2026-12-15)

The release candidate lockfile was refreshed within the existing Composer constraints. The verified package versions are:

- `laravel/framework` v13.47.0
- `guzzlehttp/guzzle` 8.8.0
- `league/commonmark` 2.10.12
- `nesbot/carbon` 3.15.2

The dependency refresh workflow completed successfully and `composer audit --locked` reported no known security vulnerability advisories. This is dependency-audit evidence for this lockfile only; it does not replace application security review, penetration/abuse testing, or live deployment verification. Keep the lockfile committed and use `composer install` for reproducible builds.
