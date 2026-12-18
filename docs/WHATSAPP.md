# WhatsApp Cloud API Integration

## 1. Supported integration

Use Meta's official WhatsApp Business Platform Cloud API. No WhatsApp Web, QR-login session, browser automation, unofficial library, or reverse-engineered endpoint is permitted.

Start development with a Meta test business/phone number. The first setup screen stores a tenant's Phone Number ID, WABA ID and access token encrypted at rest. A Meta Graph API verification action checks the configured phone number and confirms it appears under the configured WABA before setting the connection active. Optional Meta Embedded Signup is implemented when the central Meta App configuration is present; manual connection setup remains available as a fallback.

## 1A. Account ownership and billing
- Junction Systems owns one central Meta Developer App for the platform.
- Each client connects its own WABA and phone number through the platform onboarding flow. Meta Embedded Signup exchanges the temporary signup code, verifies the returned phone/WABA relationship, subscribes the WABA to the central app, registers the phone number, and stores the tenant token encrypted. Manual connection setup remains available as a fallback.
- The client must retain ownership of the WABA and its Meta billing/payment method. Applicable message charges must be billed by Meta to the client's own WABA/payment arrangement, not to Junction Systems merely because the central app is used.
- Before enabling live traffic, verify the WABA business ownership, phone-number mapping, billing/payment arrangement and the applicable Meta pricing category/country. If client-side billing cannot be confirmed, keep live sending disabled and escalate for manual review.
- Test/sandbox traffic and live production traffic must be clearly distinguished in the UI.

## 2. Tenant connection mapping

Persist the verified relationship between tenant, WABA/business account, and phone_number_id. Incoming webhook events are routed to a tenant only by matching a known active, Meta-verified phone_number_id. If no unique active mapping exists, quarantine the event and alert platform operations; never guess a tenant.

Access tokens are encrypted at rest and omitted from dashboard props. App secrets remain environment configuration. Neither is returned to dashboard clients or written to logs.

## 3. Webhook verification

### GET subscription verification
- Implemented at `/api/webhooks/meta/whatsapp`.
- Read Meta's verification mode, verify token, and challenge parameters.
- Compare mode and configured verify token using constant-time comparison where practical.
- Return the challenge only when verification succeeds.
- Do not expose secrets in error messages.

### POST event validation
- Implemented raw-body HMAC-SHA256 validation with constant-time signature comparison and a 1 MiB request limit.
- Preserve the raw request body.
- Validate `X-Hub-Signature-256` using HMAC-SHA256 and the configured Meta app secret.
- Use constant-time comparison.
- Reject invalid signatures before parsing or persisting business actions.
- Validate payload shape and size; tolerate unknown event fields for forward compatibility.

## 4. Inbound event pipeline

1. Validate signature and basic payload shape (implemented).
2. Extract stable provider event/message identifiers and integration routing identifiers.
3. Insert the event into `webhook_events` with a unique SHA-256 idempotency key and encrypted payload (implemented).
4. If already present, do not create another event row; if it is still pending, safely re-dispatch its job so a prior queue-dispatch interruption can recover (implemented).
5. Commit durable storage before acknowledgement (implemented).
6. Return a successful acknowledgement promptly (implemented).
7. Dispatch `ProcessMetaWebhookEvent` after commit; it runs with five attempts and bounded backoff, uses a row lock plus a transaction, restores tenant context, and marks the event processed only after normalized writes commit.
8. Persist normalized customer, conversation and encrypted message/status records; duplicate provider message IDs do not create duplicate messages (implemented).
9. For a newly stored inbound text message, enqueue one `ProcessBookingConversationReply` job after commit. It rechecks tenant, conversation, latest inbound message and `AUTO_ACTIVE`, then routes booking intents to the deterministic booking conversation handler before any AI FAQ work. If the message is not part of a booking flow, it dispatches `GenerateAutomatedFaqReply`; duplicate inbound events do not enqueue duplicate router jobs.
10. Retry status events that arrive before the outbound message transaction commits; do not discard early provider status updates.
11. Recheck human handover before AI processing and again inside the outbound sender. If grounded FAQ evidence is unavailable, transition the conversation to `WAITING_FOR_STAFF`.

Do not call Groq, Google Calendar, or other slow remote services before acknowledging a webhook.

## 5. Customer booking conversation

- Implemented: the deterministic WhatsApp booking handler starts on explicit booking intent and guides the customer through service, date, staff preference and available slot selection.
- Offered service/staff/slot options are stored in a tenant-scoped encrypted conversation booking session; expired/cancelled sessions can be restarted.
- Selecting a slot creates a tenant-idempotent temporary hold. The queued booking reply job invokes the Google Calendar confirmation saga and re-reads persisted appointment state before replying.
- The customer is told an appointment is confirmed only after Google event creation and local confirmation succeed. Definite conflicts/failures are reported as not confirmed; ambiguous outcomes remain pending.
- The booking-first router falls back to grounded FAQ processing for non-booking messages. Human takeover remains a hard send gate.
- Implemented: customers can request a new date/time for an already-confirmed appointment through WhatsApp. The flow checks availability with the existing team member and commits the new time only after Google Calendar confirms the update; ambiguous outcomes retain the previous confirmed time while reconciliation runs.
- Implemented: customers can cancel a confirmed appointment through WhatsApp. The calendar deletion must succeed before the appointment is marked cancelled; an ambiguous/failed calendar result is not reported as a completed cancellation.
- Cancellation is not automated while a calendar confirmation is already in progress; the customer is directed to staff for review.

## 6. Outbound messaging

- Implemented: text-only outbound sends use the official Graph API adapter and a tenant-active connection.
- Enforce the 24-hour customer service window from the latest inbound message; outside the window, free-form text is blocked and an approved template is required. See [Meta WhatsApp Business Policy](https://whatsappbusiness.com/policy/).
- Automation sends are allowed only in `AUTO_ACTIVE`; staff sends require `HUMAN_ACTIVE` and the assigned user.
- The sender locks the conversation row through the bounded provider request so a concurrent handover transition cannot overtake an already-authorized send.
- Automated replies carry a same-tenant unique reference to the inbound message that triggered them; a repeated job does not send a second reply.
- A newer inbound message or human takeover suppresses stale queued AI work.
- Ambiguous timeouts/5xx outcomes are stored as `unknown`; never blindly retry them.
- A tenant-scoped conversation inbox now supports staff assignment, take-over, manual replies, encrypted internal notes, close/reopen (admin only), and explicit release back to automation.
- Approved template synchronization and staff template sending are implemented. Staff notifications, invitation flow and real-time updates must be assessed against their dedicated feature documentation rather than inferred from this messaging integration.
- Route every outbound request through a single Meta adapter.
- Validate recipient, message type, template approval, locale, and policy constraints before send.
- Store an outbound attempt before the network call.
- Use a stable internal idempotency/correlation key.
- Persist Meta's message ID and response status.
- Process delivery-status webhooks to update sent/delivered/read/failed states (implemented; an early status event retries if its outbound message row has not committed yet).
- Retry only errors classified as transient. Avoid blindly retrying ambiguous timeouts that may have resulted in a successful provider send.
- Respect Meta's current messaging window, template, quality, and opt-in rules; verify policy details during implementation against current official documentation.

## 7. Human handover safety

Before every automated outbound send, reload/verify conversation automation state. If state is HUMAN_ACTIVE or WAITING_FOR_STAFF, suppress the send and retain the work item for staff or discard it according to the workflow. A queued AI response must not leak after staff has taken over.

## 8. Operational handling

- Maintain a dead-letter/failed-event view.
- Record correlation IDs and sanitized error details.
- Provide safe replay for idempotent event handlers.
- Never replay a side effect without checking its idempotency record.
- Alert on signature failures, unmapped phone IDs, persistent webhook errors, and queue backlog.
- Keep webhook endpoint independent from dashboard authentication; secure it through Meta signature validation and strict request validation.
