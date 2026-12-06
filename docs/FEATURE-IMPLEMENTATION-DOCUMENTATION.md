# WhatsApp Business Platform — Feature & Implementation Documentation

> Source audited: `haseeb1984/whatsapp-business-platform`, branch `main`. This is a multi-tenant Laravel 13/React 19 platform using official Meta Cloud API; live provider and production infrastructure acceptance remain separate from CI.

## 1. Product architecture
One application serves multiple independent businesses. Each tenant configures its own WhatsApp Business connection, business profile, FAQs, services, staff, schedules, booking rules and Google Calendar. Stack: Laravel 13/PHP 8.3+, React 19/TypeScript/Inertia/Vite, Neon PostgreSQL, database queue processed in bounded cron batches on Hostinger Business, Groq AI and official Meta WhatsApp Cloud API.

## 2. Roles
- **Platform admin:** platform dashboard, tenant search, usage summaries, audit history and operational alerts.
- **Tenant owner/admin:** business profile, WhatsApp connection, FAQs, services, staff, hours, holidays, booking policies, calendar mappings and members.
- **Tenant staff:** assigned inbox/conversation/booking operations according to tenant role; staff denial matrix protects sensitive configuration.
- **Customer/contact:** sends WhatsApp messages, asks FAQs, requests appointments, confirms/reschedules/cancels through supported conversation flow.
- **Background worker:** processes inbound webhooks, outbound outbox messages, reminders and calendar sync with tenant context.

## 3. Feature workflows
### Onboarding and tenant setup
1. User registers/verifies email and creates or joins workspace.
2. Tenant context is resolved for each request; tenant-owned models fail closed without valid scope.
3. Owner configures business identity, timezone/locale, hours, holidays, services/pricing, staff and booking policies.
4. Owner connects Meta WhatsApp account and completes phone/WABA verification.
5. Owner authorizes Google Calendar OAuth (state/PKCE), chooses writable calendar and maps staff calendars.

### WhatsApp messaging and inbox
1. Meta webhook arrives; signature is verified and event is persisted/deduplicated before acknowledgement.
2. Queue worker processes inbound message and correlates customer/conversation.
3. Inbox shows tenant-scoped conversation; staff can assign/take over, reply manually, add internal notes or pause/resume automation.
4. AI FAQ assistant uses published FAQ evidence and deterministic business facts.
5. Unsupported questions are handed to a human rather than answered with invented policy/price/availability.
6. Outbound messages are inserted through transactional outbox; worker claims and sends through Meta API.
7. Delivery statuses correlate to outbound messages; stale/unknown outcomes are reconciled.

### Appointment booking and Calendar
1. Customer starts booking via WhatsApp conversation.
2. Intent router identifies booking/service/date/staff requirements and calls business tools.
3. Availability checks timezone, service/staff eligibility, business hours, exceptions, holidays and temporary holds.
4. Google FreeBusy checks external calendar conflicts.
5. Confirm only after calendar event and local appointment persistence succeed.
6. Confirmation/cancellation/reschedule updates both systems; ambiguous Calendar outcomes enter reconciliation.
7. Reminders are queued; outside Meta's 24-hour customer-service window use approved templates.

### FAQs and AI
Groq provider is behind an AI interface. Retrieval uses published FAQ content plus deterministic facts. AI usage quota is tracked. Tool registry constrains actions; safe human handover is a hard gate.

## 4. Settings and configuration
Tenant profile/timezone/locale, business hours/holidays, services/prices, staff working hours/exceptions, booking policy, FAQ publication, Meta app/WABA/phone/token/webhook settings, approved template catalogue, Google OAuth credentials/calendar selection/staff mapping, AI provider and quota, notification preferences. Environment config includes Neon PostgreSQL, APP key, Meta and Google secrets, queue/cron and Groq. Hostinger shared hosting uses bounded database queue cron; Redis/WebSockets/always-on workers are not assumed.

## 5. Database and integrations
22 tenant-owned models have fail-closed scoping. Entities include Tenant/User/Membership/Invitation, BusinessProfile, BusinessHour/Holiday, Service/Staff/availability, FAQ, WhatsAppConnection/Template, Conversation/Message/BookingSession, Appointment/Event/Reminder/Reschedule, WebhookEvent, CalendarConnection, Notification and AuditEvent. Tenant-aware composite foreign keys and bulk-write protection enforce isolation. Integrations: Meta Cloud API, Google Calendar OAuth/FreeBusy/events, Groq, Neon PostgreSQL and Laravel database queue.

## 6. Automation and message/payment rules
- Meta inbound webhook signature and idempotency are required.
- Outbound text/template sends use transactional outbox after commit; duplicate-job claims and pending recovery are implemented.
- Approved templates are required outside 24-hour window.
- Human takeover pauses automation; unsupported FAQs hand over.
- Appointment reminders are queued; Calendar is authoritative for availability conflicts.
- No payment gateway/commission engine is evidenced in this platform.
- Queue processing is bounded cron batches, not a persistent worker.

## 7. Errors and edge cases
- Tenant scope missing/invalid: fail closed.
- Duplicate webhook: idempotent event handling.
- Outbound unknown/stale send state: reconciliation, not blind duplicate resend.
- Meta rate-limit/provider errors: retryable job handling and explicit state.
- Calendar busy: reject/offer alternatives; never confirm before successful sync.
- Calendar API ambiguous response: reconcile remote event before retry.
- Timezone/DST, overlapping holds and concurrent slot claims need concurrency-safe checks.
- Staff-role denial matrix must be extended for new routes.
- Queue latency/throughput limited by cron frequency and Hostinger plan.
- AI unsupported facts must hand off; never invent bookings, prices or policies.

## 8. Implementation and testing status
**Implemented:** tenant foundation/isolation, business configuration, official Meta setup/webhooks, encrypted messages/credentials, outbox dispatch/reconciliation, inbox, grounded FAQ AI, booking, Google Calendar, reminders, dashboards and audit export. README reports latest CI run 45754748966 passed SQLite/PostgreSQL 16 feature suites, migration rollback/replay, dependency audits and Vite build. This is CI evidence, not live Meta/Google/Neon/Hostinger acceptance. Production gates: Neon connection/TLS and migration rehearsal, Hostinger runtime/cron, live Meta/Google validation, load/penetration tests, backup/restore, deployment rehearsal and Meta production onboarding.


---

## 9. Re-audit update — 6 December 2026

> **Reviewed source snapshot:** `main`, tree/commit `da8bde107340c9fe62b9b84b429789a973a050d8`. This pass inspected the current repository tree (361 entries), route groups and middleware, tenant scoping, Meta webhook ingestion and processing, outbound message outbox, WhatsApp connection/template management, AI quota/provider handling, booking and Google Calendar orchestration, database constraints, operator commands, and the related feature tests. This is a static source review plus inspection of GitHub Actions metadata; no live Meta, Groq, Google, Neon or Hostinger credentials/runtime were exercised.

### 9.1 Confirmed implementation beyond the earlier summary

- **Tenant isolation:** `ResolveTenant` resolves an active membership, `RequireTenantRole` checks the role in `TenantContext`, and the tenant-owned model concern fails closed when no context exists. The custom builder protects bulk inserts/upserts and blocks tenant reassignment.
- **Meta webhook:** GET verification and POST HMAC-SHA256 validation are separate routes; POST checks the raw body, caps payload size at 1 MiB, encrypts and persists events, maps phone-number IDs to active tenants, quarantines unmatched events and dispatches idempotent processing after commit.
- **Message delivery:** outbound text and approved templates are stored as a durable outbox; the worker claims pending rows, checks conversation state and the 24-hour text window, sends through the official Graph API, correlates provider IDs and records ambiguous outcomes as `unknown` rather than blindly resending.
- **Human inbox:** staff take/release/assign conversations, send manual replies, add internal notes, and pause automation. Staff assignment and conversation ownership checks are enforced server-side.
- **AI:** Groq is behind an interface; FAQ responses are selected from published tenant FAQs and return approved source text. Business tools are allowlisted and read-only. Daily request/token reservations and usage telemetry are implemented.
- **Booking:** timezone-aware service/staff availability, business hours/holidays, staff exceptions, temporary holds, concurrency protection, Google FreeBusy, deterministic Calendar event IDs, reschedule/cancel reconciliation and approved-template reminders are represented in code and tests.
- **Operations:** bounded queue dispatch/recovery commands, stale outbound reconciliation, appointment recovery, failed webhook replay, AI usage pruning, readiness/preflight checks and platform operational alerts are present.
- **Test coverage:** the tree includes dedicated feature tests for tenant isolation/role denial, webhook signatures and processing, outbound outbox, Meta template sync, AI quotas, booking concurrency, Google Calendar reconciliation, scheduler configuration and PostgreSQL multi-worker contention. Test presence is not the same as a current passing CI run.

### 9.2 Newly identified gaps and defects

#### High priority

1. **WhatsApp template catalog can retain stale templates.** `WhatsAppConnectionController::syncTemplates()` upserts only the templates returned by Meta. It does not mark previously stored templates as removed/inactive when they disappear from the provider's current catalogue. An old locally stored template can therefore remain marked `APPROVED` and appear selectable even after it has been deleted or removed remotely. Reconcile the full provider snapshot per connection: mark unseen templates unavailable, preserve audit history, and prevent sending any template not confirmed in the latest sync.
2. **Unmatched webhook events have no automatic tenant re-mapping path.** `MetaWhatsAppWebhookController::receive()` correctly quarantines unknown, disabled or suspended phone-number IDs as `unmatched` with a null tenant. The failed-event replay command only replays failed events already associated with an active tenant. If a valid connection is configured after an event was quarantined, there is no reviewed operator workflow to safely map and replay that unmatched event. Add a guarded command that re-resolves the phone-number ID, checks active tenant ownership, and requires explicit operator intent.
3. **Platform dashboard does not expose webhook backlog/dead-letter health.** The dashboard aggregates outbound delivery, queue, AI and Calendar health, but does not surface counts/age for unmatched, pending, failed or repeatedly retried webhook events. Operators may not notice inbound automation has stopped while general queue metrics look healthy. Add webhook status counts, oldest pending age, last successful receipt/processing time and a link/command for safe replay.
4. **Current GitHub Actions status is not a passing verification checkpoint.** The latest run inspected, [CI run 47655700482](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/47655700482), ended in failure on the current source commit. Its job metadata shows `runner_id=0`, an empty runner name and no executed steps; the job log artifact was unavailable. This indicates the workflow did not reach test execution, not that PHP tests or the application code failed. Re-run CI and record a completed run with all steps before treating the current commit as CI-verified. The README's older passing run is historical evidence, not a substitute for this current checkpoint.
5. **AI token reservation can be stranded across midnight.** `AiUsageQuota::reserveRequest()` reserves tokens against the current date, but `finalizeTokenReservation()` independently looks up the date at completion. A request that starts before midnight and finishes after midnight can fail to release the previous day's reservation because finalization looks at the new day's row. Pass the original reservation date (or reservation ID) through finalization and test a request crossing midnight.

#### Medium priority

6. **Template sync is not a transactional snapshot.** The controller writes templates one by one without wrapping the full sync in a transaction or recording a sync generation/status. A database error partway through can leave a mixed catalogue. Combine this with the stale-template reconciliation above: fetch first, then atomically apply the complete snapshot and record sync time/result.
7. **Webhook operator observability is incomplete.** Events store status, attempts, received/processed timestamps and a safe error summary, and the CLI can replay a failed event by ID. There is no tenant-safe/platform-admin UI to inspect event metadata, find unmatched events, or correlate an inbound provider message to its processing outcome. Add a restricted operational event viewer that never displays decrypted raw payloads by default.
8. **Inbound non-text messages are stored but not fully handled by automation.** The webhook worker persists message type and metadata, but automated reply dispatch is limited to non-empty text messages. Image, audio, document, location and interactive replies need explicit supported/unsupported handling, user-facing fallback and (if desired) secure media retrieval/retention controls.
9. **AI quota reservation has no explicit reconciliation job for abandoned reservations.** Provider finalization is protected by `finally`, but process termination between reservation and finalization can leave reserved tokens in the daily counter. Add bounded cleanup for reservations older than a safe lease, ideally by persisting reservation records with ownership/expiry instead of relying only on a daily aggregate.
10. **Staff data visibility needs a documented business policy.** Appointment dashboard data is tenant-scoped, but staff-role users can access the tenant appointment index and customer selector. Confirm whether every staff member should see all tenant customers/appointments or only assigned appointments; if restricted visibility is intended, enforce it in backend queries and add cross-staff denial tests.
11. **Connection/template lifecycle needs explicit revocation behaviour.** Removing or disabling a WhatsApp connection should also make its templates unavailable for sending and should expose pending outbox messages tied to that connection as failed/review-required. Verify this lifecycle with a regression test; do not silently switch queued messages to a different phone number.
12. **Production provider acceptance remains unverified.** Unit/feature tests use fakes and CI PostgreSQL. Live Meta app review/permissions, webhook delivery, template approval/quality changes, Groq limits, Google OAuth consent/scope verification, Neon TLS/migrations, Hostinger cron frequency and queue throughput still require staging evidence.

### 9.3 Documentation consistency corrections

- `docs/SECURITY.md` still says explicit dead-letter replay tooling is pending. The current `routes/console.php` includes `webhooks:replay-failed`, and `tests/Feature/FailedWebhookReplayCommandTest.php` verifies active-tenant replay and rejection of non-failed/suspended-tenant events. The security document should be corrected in a follow-up documentation pass.
- The existing README and go-live documents correctly distinguish CI evidence from live provider/hosting acceptance. Keep that distinction; do not label the platform production-ready solely from unit tests.

### 9.4 Priority roadmap

| Priority | Work item | Acceptance criteria |
|---|---|---|
| P0 | Re-run current CI | A completed workflow run executes all test, migration, dependency audit and frontend build steps successfully on the reviewed commit. |
| P1 | Reconcile Meta template catalogue | Deleted/unseen templates become unavailable; partial sync cannot leave a mixed active catalogue; only current provider-approved templates can be sent. |
| P1 | Unmatched webhook re-mapping | Operator command safely re-resolves phone-number ownership, refuses suspended/unknown connections and queues only explicitly selected events. |
| P1 | Webhook health dashboard | Platform admin can see unmatched/pending/failed counts, oldest event age and safe replay action without exposing decrypted payloads. |
| P1 | Fix AI quota midnight accounting | Reservation date/ID is persisted and finalization always releases the original reservation; a midnight-boundary regression test passes. |
| P2 | Add webhook event operations UI | Search/filter by status, provider ID and date; redact payloads; audit replay actions; enforce platform-admin access. |
| P2 | Define media-message support | Explicit supported message types, fallback responses, media retention and privacy controls are documented and tested. |
| P2 | Define staff data visibility | Product policy for tenant-wide versus assigned-only customer/appointment access is approved and enforced by backend query scopes. |
| P2 | Connection revocation lifecycle | Disabled/deleted connections cannot be used by queued sends; affected messages are visible for operator review. |
| P2 | Complete live staging acceptance | Meta, Google, Groq, Neon and Hostinger checks have dated evidence, including cron, queue, backup/restore and webhook round-trip. |

### 9.5 Updated status assessment

- **Core multi-tenant platform:** implemented with extensive isolation and authorization regression coverage.
- **WhatsApp inbound/outbound:** implemented for text and approved templates, with signature checks, durable webhook/outbox records and ambiguity-safe delivery handling.
- **Template lifecycle:** sync and sending exist; stale remote deletions are not reconciled.
- **Inbox/human handover:** implemented; staff-wide customer/appointment visibility requires an explicit product decision.
- **AI FAQ/business tools:** grounded, allowlisted and metered; quota midnight/abandoned-reservation accounting needs hardening.
- **Booking/Google Calendar:** substantial workflow and concurrency/recovery logic implemented; live provider acceptance remains pending.
- **Operations:** queue and webhook recovery commands exist; webhook health visibility and unmatched-event re-mapping are missing.
- **CI:** latest inspected run did not allocate a runner and executed no steps. Current code must not be called CI-passing until a new completed run verifies it.
- **Production readiness:** not yet established. Live Meta/Google/Neon/Hostinger validation, load/penetration tests and backup/restore evidence remain mandatory.

**Audit conclusion:** This is a mature, extensively tested multi-tenant WhatsApp booking and customer-communication platform with strong tenant isolation, outbox and Calendar reconciliation patterns. The next engineering work should focus on current CI execution, Meta template lifecycle consistency, unmatched webhook operations, webhook observability and AI quota reservation correctness. Do not deploy to production until the go-live checklist has current, dated provider and hosting evidence.
