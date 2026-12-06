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
