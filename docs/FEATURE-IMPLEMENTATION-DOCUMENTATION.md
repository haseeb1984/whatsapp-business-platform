# WhatsApp Business Platform — Complete Product Feature Catalogue

> **Portfolio source of truth**  
> Product: **WhatsApp Business Platform — Multi-Tenant Customer Messaging, AI Assistance & Appointment Booking SaaS**  
> Repository: `haseeb1984/whatsapp-business-platform` · Documentation snapshot: 6 December 2026  
> This catalogue covers the complete product experience, including current platform capabilities and planned expansion.

## 1. Product overview and positioning

WhatsApp Business Platform is a multi-tenant SaaS solution that helps service businesses manage customer conversations, automate routine enquiries, coordinate human support, and accept appointment bookings through the official Meta WhatsApp Business Platform.

Each business operates in its own workspace with its own profile, WhatsApp connection, services, staff, opening hours, FAQs, appointments, conversations and customer records. The platform combines a shared inbox, AI-assisted customer support, service discovery, appointment scheduling, staff availability and Google Calendar synchronization in one configurable application.

**Target users**
- Salons, spas, clinics and appointment-based service businesses.
- Local service providers and customer-facing SMBs.
- Businesses handling high volumes of WhatsApp enquiries.
- Multi-branch or multi-brand service operators.
- Teams that need both AI-assisted automation and human customer support.

**Core value proposition**
- Manage multiple businesses through one multi-tenant platform.
- Centralize WhatsApp customer conversations and staff collaboration.
- Automate frequently asked questions using approved business knowledge.
- Guide customers through service discovery and appointment booking.
- Coordinate staff schedules, working hours, holidays and calendar availability.
- Keep human agents in control through explicit handover.
- Track messages, appointments, reminders and operational activity.

## 2. Platform architecture and business tenancy

- Laravel application with React, TypeScript and Inertia user interface.
- Multi-tenant SaaS model with tenant-scoped business records.
- Tenant context resolved through authenticated membership and verified integration mappings.
- Business workspace and membership management.
- Role-based business administration and staff access.
- Official Meta WhatsApp Business Cloud API integration.
- PostgreSQL-compatible data model and Laravel migrations.
- Queue jobs for webhook processing, messaging, AI replies, reminders and Calendar synchronization.
- Google Calendar OAuth and event synchronization.
- Groq-powered AI provider abstraction.
- Platform operations dashboard and operational commands.

### User roles

| Role | Capabilities |
|---|---|
| Platform owner / super administrator | Manage tenant operations, platform readiness, operational visibility, platform alerts and support workflows. |
| Business owner / administrator | Configure business profile, WhatsApp connection, services, FAQs, staff, schedules, booking policies, Calendar and team access. |
| Business staff / agent | Work with assigned conversations, reply to customers, add internal notes and take/release human handover. |
| Customer | Contact the business through WhatsApp, ask questions, explore services and request or manage appointment interactions. |
| Scheduled processor | Process webhooks, outbound messages, AI reply jobs, reminders, Calendar synchronization and reconciliation tasks. |

## 3. Business workspace and configuration

### Tenant onboarding
- Business workspace creation.
- Business owner account and membership.
- Tenant profile and business identity.
- Workspace selection for users with multiple memberships.
- Tenant invitations.
- Staff membership and role management.
- Tenant-scoped dashboard and operations.

### Business profile
- Business name and contact information.
- Business address and locale.
- Timezone configuration.
- Business profile details used in customer communication.
- Tenant-specific service and booking context.

### Business hours and holidays
- Weekly business hours.
- Daily opening and closing times.
- Business timezone-aware schedule.
- Holiday calendar.
- Full-day business closures.
- Special-hours and date-specific schedule handling.
- Customer-facing opening-hours answers through deterministic intent handling.

### Booking policies
- Minimum booking notice.
- Booking horizon.
- Slot interval.
- Temporary booking-hold duration.
- Booking policy administration.
- Timezone-aware availability rules.

## 4. WhatsApp Business connection and Meta integration

### Official WhatsApp Cloud API
- Official Meta WhatsApp Business Platform integration.
- Tenant-specific WhatsApp connection.
- Phone Number ID and WhatsApp Business Account ID association.
- Encrypted access-token storage.
- Meta Graph API connection verification.
- Webhook subscription verification.
- Signed webhook event validation.
- Inbound message and status event intake.
- Provider message identifiers.
- Outbound message delivery through the official Graph API.
- Provider template synchronization and sending.
- WhatsApp account connection management.

### Webhook event processing
- Meta GET subscription challenge handling.
- POST webhook signature verification.
- Raw event payload preservation in encrypted form.
- Durable webhook event inbox.
- Event deduplication using stable idempotency identifiers.
- Queue-based webhook processing.
- Retry and recovery of pending events.
- Normalized customer, conversation and message records.
- Message status updates.
- Tenant routing through verified active phone-number mappings.

### WhatsApp templates
- Template catalogue synchronization.
- Template name, language and provider status.
- Template components.
- Approved template selection for outbound messaging.
- Template-based notifications and business-initiated messages.

## 5. Shared WhatsApp inbox and team collaboration

### Conversation inbox
- Central business conversation list.
- Customer identity and conversation history.
- Inbound and outbound message timeline.
- Conversation status and automation mode.
- Conversation assignment.
- Staff ownership and handover state.
- Conversation search and operational views.
- Saved inbox views.
- Conversation activity history.

### Human support tools
- Assign conversation to a staff member.
- Human takeover of an AI-managed conversation.
- Pause automated replies while staff is handling the customer.
- Explicit release/resume of automation.
- Internal conversation notes.
- Assignment notifications.
- Handover notifications.
- Staff collaboration and activity records.

### Inbox productivity and service operations
- Saved views for common inbox workflows.
- SLA policy configuration.
- SLA pause/resume behaviour.
- Conversation activity tracking.
- Notification inbox.
- Notification preferences.
- Staff-facing assignment and handover alerts.
- Inbound media record and storage support.

### Conversation lifecycle
1. Customer sends a WhatsApp message.
2. Meta webhook validates and records the event.
3. Customer and conversation are resolved within the correct business tenant.
4. Conversation appears in the shared inbox.
5. Conversation can be assigned to a staff member.
6. AI automation handles eligible enquiries when active.
7. Staff can take over, add notes and reply manually.
8. Staff releases the conversation when automation may resume.

## 6. AI customer assistant and business knowledge

### AI provider
- Groq AI provider integration.
- Provider interface abstraction.
- Configurable model and API settings.
- AI response generation and structured result handling.
- AI usage quota service.
- AI usage event recording.
- Provider telemetry including request outcome, latency and token usage.

### FAQ and knowledge management
- Business FAQ creation and management.
- Published and archived FAQ records.
- Tenant-specific approved knowledge.
- Locale-aware FAQ retrieval.
- Keyword-based candidate ranking.
- Grounded FAQ answer selection.
- Source-linked answer context.
- Human handover when business knowledge does not support an answer.

### Business intent recognition
- Deterministic business-intent routing.
- Service catalogue and pricing questions.
- Business hours questions.
- Weekly, today and tomorrow opening-hours queries.
- Public business contact information.
- English, Urdu and Roman Urdu intent patterns.
- Common colloquial customer phrasing support.

### AI tool assistant

- Explicit read-only tool allowlist: list active services, search services, retrieve business hours, retrieve public business contact details, read booking policy and list available appointment slots.
- Tool selection is limited to one declared tool per customer request.
- The application validates the decision envelope, tool name, exact argument keys, types and value bounds before execution.
- Service lookup returns configured active service names, prices, currencies and durations; availability lookup uses the existing tenant-scoped booking engine.
- Availability tools return candidate times only; they do not create booking holds, appointments or Calendar events.
- Allowlisted business tool registry.
- Structured intent and tool selection.
- Validated tool arguments.
- Tenant-scoped business data access.
- Read-only business tools for supported customer enquiries.
- FAQ and tool assistant orchestration.
- Safe handover when a request cannot be answered with approved evidence.

### AI usage and administration

- Atomic per-tenant daily provider-request and estimated-token reservations can be configured through platform settings.
- Daily counters track provider requests, reserved tokens and provider-reported token totals.
- AI usage events record provider/model, outcome, HTTP status, latency and token counts without retaining prompts, completions, customer identifiers or credentials.
- Business dashboards expose workspace usage summaries; platform operations provides global and per-tenant provider indicators.
- Daily usage-event pruning and bounded retention controls.
- Per-tenant AI usage accounting.
- Daily usage counters and quota reservation.
- Request and token usage summaries.
- Provider success/failure and latency telemetry.
- Business-level AI usage dashboard.
- Platform-level AI operations indicators.
- Scheduled AI usage data retention/pruning.

### Automated reply workflow
1. New inbound text message is stored.
2. Conversation and latest inbound message are checked.
3. Automation and human-handover state are verified.
4. Deterministic business intent is evaluated.
5. Approved FAQ knowledge is retrieved where relevant.
6. Supported business tools provide validated read-only information.
7. Grounded response is sent through WhatsApp.
8. If the business knowledge is insufficient, the conversation is routed to staff.

## 7. Appointment booking and service scheduling

### Service catalogue
- Business service creation and management.
- Service name and description.
- Service price.
- Service duration.
- Service-specific booking context.
- Staff-to-service assignment.
- Service selection through booking conversations.

### Staff management
- Staff profiles.
- Staff-service eligibility.
- Staff working hours.
- Weekly staff schedules.
- Date-specific availability exceptions.
- Staff leave and special-hours overrides.
- Optional preferred staff selection.
- Any-available-staff booking option.

### Availability engine
- Business hours and timezone.
- Business holiday and special-hours rules.
- Staff weekly schedules.
- Staff date-specific exceptions.
- Service duration and buffers.
- Booking notice and booking horizon.
- Slot interval and temporary holds.
- Existing appointment conflict checks.
- Google Calendar FreeBusy availability.
- Timezone-aware local slot presentation and UTC storage.

### Appointment lifecycle

- Business appointment dashboard lists customer, service, staff, local appointment time, price, status, Calendar synchronization state and reminder status.
- Business users can inspect availability, create temporary holds, confirm/reconcile Calendar synchronization, reschedule appointments, cancel confirmed appointments and cancel holds.
- Appointment records preserve service name, price, currency and duration snapshots for historical context.
- Appointment request.
- Availability search.
- Temporary slot hold.
- Calendar synchronization.
- Appointment confirmation.
- Appointment events and lifecycle history.
- Appointment rescheduling workflow.
- Appointment cancellation workflow.
- Booking status and reconciliation.
- Appointment dashboard and staff operations.

### Booking through WhatsApp
1. Customer expresses booking intent.
2. Assistant presents configured services.
3. Customer selects a service.
4. Customer provides a preferred date.
5. Customer selects a named staff member or any available staff.
6. System calculates available slots using business and staff schedules.
7. Customer selects a slot.
8. A tenant-scoped temporary hold is created.
9. Google Calendar synchronization is processed.
10. Customer receives confirmation only after the appointment and Calendar event are committed.

### Booking conversation sessions
- Conversation-scoped booking session.
- Persisted service/date/staff/slot selections.
- Expiring session handling.
- Customer flow restart after an expired or cancelled selection.
- Idempotent booking hold creation.
- Queued booking confirmation workflow.

## 8. Google Calendar integration

### Account connection
- Google OAuth connection.
- OAuth state and PKCE validation.
- Tenant-bound Calendar connection.
- Google account identity.
- Encrypted access and refresh tokens.
- Access-token refresh.
- Calendar selection and writable calendar listing.
- Calendar disconnect and token revocation.

### Calendar availability and events
- Google Calendar FreeBusy lookup.
- Staff calendar association.
- External busy-period exclusion.
- Availability recheck before event creation.
- Appointment event creation.
- Deterministic event identifiers.
- Appointment-to-event relationship.
- Event synchronization status.
- Appointment reschedule synchronization.
- Calendar cancellation and recovery workflows.

### Calendar reliability

- Google Calendar appointment operations use deterministic event IDs so retries can look up an existing event before creating another.
- Confirmed appointments require the external Calendar event ID and committed local state.
- Definite Calendar conflicts release the temporary hold; ambiguous provider outcomes remain pending for reconciliation.
- Appointment cancellation is committed only after the corresponding Google Calendar event deletion succeeds.
- Reschedule operations use idempotency keys and a dedicated reschedule lifecycle record.
- Pending Calendar synchronization state.
- Ambiguous outcome tracking.
- Calendar reconciliation.
- Recovery commands for pending appointments.
- Concurrency-safe booking holds.
- Idempotency for repeated booking requests.
- Tenant-level booking coordination.

## 9. Appointment reminders and customer notifications

### Appointment reminders

- Schedule WhatsApp reminders 24 hours and 2 hours before a confirmed appointment when the scheduled time is still in the future.
- Reminder records have their own idempotency key, processing state, attempt count and associated outbound message.
- Reminder delivery requires a confirmed appointment, an open customer conversation and an active automation state.
- Use a configured approved Meta template and language for reminders outside the 24-hour customer-service window.
- Cancel pending reminders when the associated appointment lifecycle changes.
- Scheduled appointment reminder records.
- Reminder processing jobs.
- WhatsApp reminder delivery.
- Reminder-to-message association.
- Reminder scheduling and lifecycle tracking.

### Notification system
- Business staff notifications.
- Conversation assignment notifications.
- Human handover notifications.
- Notification inbox.
- Notification preferences.
- Tenant conversation notifications.
- Platform operational alert notifications.

### Customer communication events

- Enforce Meta's 24-hour customer-service window for free-form text; approved message templates are used for eligible business-initiated communication outside the window.
- Durable outbound message records move through pending, sending and provider-result states, including sent, failed and unknown outcomes.
- Persist the outbound message before provider delivery and correlate Meta message IDs and delivery-status webhooks.
- Treat ambiguous provider timeouts as unknown outcomes rather than blindly repeating the send.
- Appointment-related WhatsApp messages.
- Booking confirmation.
- Booking status communication.
- Reschedule and cancellation communication workflows.
- Human staff follow-up through shared inbox.

## 10. Business FAQs, policies and customer self-service

- Business FAQ management.
- Service information.
- Pricing information.
- Opening-hours information.
- Business contact details.
- Booking policy context.
- Approved answer retrieval.
- Locale-aware knowledge retrieval.
- Customer self-service through WhatsApp.
- Human escalation when a question requires staff assistance.

## 11. Platform administration and operations

### Platform dashboard
- Cross-tenant platform overview.
- Tenant and workspace operational visibility.
- Platform-level service indicators.
- AI usage summaries.
- Operational alert notifications.
- Readiness and health information.

### Business dashboard
- Business profile and service operations.
- Conversation and appointment workflows.
- Staff and schedule management.
- WhatsApp connection status.
- AI usage information.
- Notification centre.

### Operational commands and recovery

- Scheduled hold expiry processes active tenants in bounded batches.
- Reminder dispatch scans due reminder records and queues tenant-scoped delivery jobs.
- Database-queue scheduling runs bounded webhook, message, AI reply, booking, Calendar and reminder jobs.
- Platform preflight validates runtime configuration such as PHP version, PostgreSQL TLS, queue/session/cache drivers, Meta credentials, SMTP, Groq and Google OAuth.
- Failed webhook event replay.
- Pending webhook processing.
- Outbound message outbox dispatch.
- Stale outbox reconciliation.
- Appointment Calendar recovery.
- AI usage event pruning.
- Platform preflight and readiness checks.
- Scheduler and queue operations.

### Audit and activity history
- Tenant and platform audit events.
- Conversation activity.
- Appointment lifecycle events.
- Staff assignment and handover history.
- Operational actions and recovery records.

## 12. Data model and core business entities

Core platform records include:
- Users.
- Tenants/business workspaces.
- Tenant memberships and invitations.
- Business profiles.
- Business hours and holidays.
- Services.
- Staff and staff-service assignments.
- Staff working hours and availability exceptions.
- FAQs.
- WhatsApp connections.
- Webhook events.
- Customers.
- Conversations.
- Messages.
- Conversation notes.
- Booking policies.
- Appointments.
- Appointment events.
- Appointment reminders.
- Appointment reschedules.
- Conversation booking sessions.
- WhatsApp templates.
- Google Calendar connections.
- Notifications and preferences.
- Audit events.
- AI usage events and daily quota records.

## 13. Security, privacy and operational governance

- Tenant-scoped business data.
- Role-based tenant access.
- Platform administrator separation.
- Encrypted WhatsApp credentials.
- Encrypted Google Calendar credentials.
- Signed Meta webhook validation.
- Durable webhook event records.
- Outbound message outbox.
- Provider message identifiers and status reconciliation.
- AI context restricted to current tenant business knowledge.
- Allowlisted AI tools with validated arguments.
- Human handover as an automation send gate.
- AI usage quota and telemetry.
- Operational audit history.

## 14. End-to-end business journeys

### Customer enquiry to human support
A customer messages the business, the event enters the correct tenant inbox, AI answers using approved business information, and the conversation can be assigned to a staff member for direct assistance.

### Customer enquiry to appointment
Customer asks about services, chooses a service and staff preference, checks available times, selects a slot and receives a booking confirmation after Calendar synchronization.

### Staff-managed customer journey
Staff opens the inbox, reviews conversation history, takes over automation, replies manually, adds internal notes and releases the conversation when ready.

### Multi-business SaaS journey
Business owner creates a workspace, configures business details and services, connects a WhatsApp number, invites staff, sets schedules and begins handling customer interactions.

### Appointment operations journey
Business configures staff working hours, service durations, holidays and booking policies; the platform calculates availability, holds selected slots, synchronizes events and sends reminders.

## 15. Product expansion roadmap

The following capabilities are part of the wider product direction and should be represented alongside the current feature set when presenting the product vision.

### Onboarding and tenant growth
- Guided Meta Embedded Signup.
- Expanded multi-number and multi-branch business onboarding.
- Advanced tenant plan and usage administration.
- More business profile and localization options.

### Omnichannel customer engagement
- Additional official messaging channels.
- Unified multi-channel customer conversation history.
- Expanded message formats and media workflows.
- Richer template lifecycle management.
- Advanced customer segmentation and broadcast campaign tools.

### AI and business automation
- Expanded AI business tool catalogue.
- More advanced service discovery and intent workflows.
- AI-assisted customer follow-up and retention journeys.
- Deeper business knowledge ingestion and content management.
- Advanced AI analytics and conversation insights.
- Additional AI provider options and model controls.

### Booking and service operations
- Expanded recurring appointments and group bookings.
- Waitlists and cancellation backfill.
- Deposits and online booking payments.
- Resource/room/equipment scheduling.
- Multi-location service and staff management.
- Advanced appointment analytics and capacity reporting.

### Customer relationship management
- Customer profiles and preferences.
- Customer lifecycle and visit history.
- Retention and re-engagement campaigns.
- Customer satisfaction and feedback workflows.
- Loyalty and membership capabilities.

### Platform and reporting
- Expanded white-label and agency administration.
- More granular staff roles and permission policies.
- Advanced SLA and team performance analytics.
- Deeper platform usage and business reporting.
- Additional integrations and operational automation recipes.


## 18. AI grounding, business tools and usage intelligence

### Approved-answer architecture
- Retrieve published FAQ entries only from the active tenant.
- Match the requested locale and fall back from a regional locale to its base language.
- Rank a bounded candidate set of up to five FAQ entries using keyword overlap.
- Return an exact approved FAQ answer directly for a sufficiently strong match.
- For ambiguous matches, Groq selects candidate FAQ IDs; the application validates each selected ID and returns the original approved FAQ answer text.
- The model selects evidence; it does not write new business facts or replace approved FAQ content.
- When evidence is weak, conflicting, unavailable or rate-limited, route the conversation to staff.

### Deterministic business-intent coverage
- Service catalogue and price enquiries.
- Business opening hours for the regular week, today and tomorrow.
- Public business contact details.
- English, Urdu and Roman Urdu customer phrasing, including common colloquial variants.
- Business hours responses account for tenant timezone, holidays and configured special hours.

### Read-only AI tool selection
- The Groq tool selector can choose at most one exact tool from the declared allowlist.
- Tools provide service listing/search, business hours, contact details, booking policy and date-specific availability.
- Exact argument schemas and bounds are validated before tenant-scoped execution.
- Available-slot lookup reads the existing booking engine and connected Calendar FreeBusy results.
- The AI tool layer does not create, confirm, cancel or reschedule appointments; booking writes remain in the deterministic booking workflow.

### Provider usage and operations
- Groq is accessed through an application provider interface with configurable model, base URL, timeout and output-token bounds.
- Provider telemetry records model, request outcome, HTTP status, elapsed time and token counts.
- Per-tenant daily request and token limits can be configured with atomic reservations.
- Business and platform dashboards summarize AI usage and provider health.
- Usage records have bounded retention and scheduled pruning; prompts, completions, customer identifiers and credentials are excluded from the usage ledger.

## 19. WhatsApp delivery and calendar-backed service operations

### Inbound event reliability
- Meta webhook challenge verification and signed POST payload validation.
- Durable, encrypted webhook event inbox with stable idempotency keys.
- Tenant resolution through the verified active Meta phone-number mapping.
- Asynchronous event processing after durable commit and prompt webhook acknowledgement.
- Duplicate provider event/message protection and delivery-status correlation.
- Retryable webhook processing with failed-event replay and operational visibility.

### Outbound message lifecycle
- Official Meta Graph API adapter for text and approved template messages.
- 24-hour customer-service window enforcement and approved-template requirements outside the window.
- Durable outbound message-row outbox with provider message ID and delivery-status tracking.
- Pending, sending, sent, failed and unknown delivery outcomes.
- Human handover and latest-inbound checks before automated delivery.
- Unknown provider outcomes are reconciled rather than blindly resent.
- Appointment reminder templates use configured template name and locale and are sent only for eligible confirmed appointments.

### Booking and calendar lifecycle
- Local availability combines business hours, holidays, staff working hours, date exceptions, service duration, buffers, booking notice, booking horizon, slot interval and active appointment holds.
- Google Calendar FreeBusy excludes external staff-calendar conflicts and is checked again before event creation.
- Timezone-aware slot presentation includes explicit UTC offsets; appointments are stored in UTC.
- Temporary holds use tenant-scoped locking and idempotency keys to prevent duplicate holds and double-booking races.
- Calendar event creation, confirmation, cancellation and reschedule operations preserve explicit synchronization state and recoverable outcomes.
- 24-hour and 2-hour WhatsApp reminders are scheduled against confirmed appointments and linked to their outbound message records.

## 20. Portfolio-ready product description

**Short description**

WhatsApp Business Platform is a multi-tenant customer engagement SaaS that combines official WhatsApp messaging, AI-powered business assistance, shared team inboxes, appointment booking and Google Calendar synchronization.

**Long description**

Built for appointment-based businesses and customer-facing service teams, WhatsApp Business Platform centralizes customer communication and service operations in one configurable SaaS environment. Businesses can connect their official Meta WhatsApp account, manage inbound conversations through a collaborative inbox, assign staff, add internal notes and take over AI-managed conversations whenever needed. Its AI assistant answers customer questions using approved business FAQs and structured service information, while guided WhatsApp booking journeys help customers select services, staff and available time slots. Business hours, holidays, staff schedules, booking policies and Google Calendar availability feed a timezone-aware appointment engine, with confirmation, rescheduling, reminders and operational recovery workflows. Multi-tenant workspaces, usage metering, platform administration and notification tools support the product as a scalable business messaging and appointment-management platform.

**Portfolio feature groups**
1. Multi-Tenant Business Workspaces
2. Official Meta WhatsApp Cloud API
3. Shared WhatsApp Inbox & Team Collaboration
4. AI-Powered FAQ & Business Assistant
5. Human Handover & Staff Assignment
6. Service Catalogue & Staff Management
7. WhatsApp Appointment Booking
8. Availability & Booking Policy Engine
9. Google Calendar Integration
10. Appointment Lifecycle & Reminders
11. Customer & Business Notifications
12. AI Usage Metering & Platform Operations
13. Audit, Recovery & Tenant Administration

## 21. Documentation conventions

- Present the product as a unified WhatsApp customer engagement and appointment operations platform.
- Include both current capabilities and planned product expansion.
- Explain that the integration uses the official Meta WhatsApp Business Platform.
- Highlight the combination of AI automation and human-controlled support.
- Treat appointment booking and Google Calendar synchronization as core product differentiators.
- Use positive, capability-focused descriptions across the portfolio feature catalogue.
- Do not invent business customers, appointment volume, response-time improvements, provider certifications or revenue outcomes.
- Publish performance and business-result metrics only when supported by project evidence.
