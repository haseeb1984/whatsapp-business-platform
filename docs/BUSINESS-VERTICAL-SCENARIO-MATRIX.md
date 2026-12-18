# Business Vertical Scenario Matrix

## Purpose

Junction WA is a multi-business WhatsApp automation platform, not a salon/appointment-only product. Every tenant selects one business type and receives the workflows relevant to that type. Shared capabilities remain available across all types, while irrelevant setup is hidden or optional.

Supported business types:
- `retail` — retail shops and ecommerce
- `salon_beauty` — salons, spas and beauty businesses
- `restaurant` — restaurants, cafes, bakeries and food delivery
- `professional_services` — agencies, consultants and other appointment/consultation businesses
- `clinic` — clinics and healthcare practices

## Product-wide acceptance rules

- All reads, writes, jobs, notifications, exports, searches and provider callbacks must remain tenant-scoped.
- A tenant can change its business type without losing historical records. Existing records must not be silently deleted or converted.
- Business-specific setup must be conditional. Retail/restaurant tenants must not be forced to configure staff rosters or appointment slots. Appointment-led businesses must not be forced to configure inventory.
- The business timezone controls opening hours, holidays, booking slots, order timestamps and customer-facing time labels.
- AI may only answer from active, tenant-approved profile, FAQ, product/menu and service information. Unknown, stale or conflicting facts go to a human.
- English, Urdu and Roman Urdu intent handling must be tested. Unsupported language/ambiguous intent must fall back safely rather than guess.
- Duplicate inbound webhook/message delivery must not create duplicate orders, appointments, stock movements, reminders or notifications.
- A provider outage, expired credential, closed business, unavailable item or exhausted AI quota must preserve a safe human-handover path.
- No payment is collected until an explicitly approved payment integration is configured. Never claim an order is paid when it is not.
- Cancellation, refund, reschedule and stock-restoration actions must be idempotent and auditable.
- Do not collect secrets, card data, passwords, sensitive health information or unnecessary personal data in WhatsApp chat.

## Shared scenarios — every business type

### Identity and configuration
- Create workspace; select each supported business type; edit name, description, contacts, address, locale and timezone.
- Required/optional fields and navigation adapt to business type.
- Configure weekly hours with up to eight intervals per day, split shifts, overnight periods, breaks, annual holidays, one-off closures and special hours.
- Multiple holidays on one date remain separate entries; any closed entry takes precedence over special hours. Weekly appointment and restaurant availability evaluates all configured intervals, including the carry-over window after midnight from the previous weekday.
- Change timezone and verify future schedules are recalculated/displayed correctly without corrupting stored instants.
- Configure approved FAQs and knowledge; edit, deactivate and delete; verify AI never uses inactive or another tenant's content.

### Customer and conversation lifecycle
- First inbound message creates one customer and one conversation; repeated webhook delivery is idempotent.
- Existing customer returning on same WhatsApp identity reuses the correct customer record.
- Human handover, assignment, notes, reopen, resolve, close and staff reassignment.
- Staff permission boundaries; business admin/manager access; membership suspension/revocation.
- Human response pauses automation; resume only through an explicit safe action.
- Groq success, timeout, quota exhaustion, invalid key, revoked key and unavailable model all have graceful fallback.
- WhatsApp 24-hour service window, approved template requirement, template rejection, delivery failure and status callbacks.
- Customer asks for a human, complains, sends unclear content, media, voice note or unsupported language.
- Data export, retention, deletion request and audit trail must preserve legal/operational constraints.

### Platform and tenant isolation
- Each tenant can connect its own Groq, SMTP, Google Calendar (where relevant), and WABA.
- A tenant cannot view or mutate another tenant's customer, message, order, appointment, product, staff, FAQ or secret.
- Platform Owner operations are separate from internal Junction Systems business workspace membership.
- Internal Junction workspace uses the same tenant workflows, is non-billable, and cannot be suspended/deleted by ordinary customer lifecycle actions.
- Provider failure/rotation/revocation is visible without exposing credentials.

## Retail / Ecommerce scenarios

### Catalog and inventory
- Create, edit, activate, deactivate, archive and delete products; SKU uniqueness per tenant.
- Categories, descriptions, images, named product variants/options with independent prices, base prices, currency, tax and discount rules. WhatsApp captures the selected variant and immutable price snapshot; inactive or repriced variants block stale confirmation.
- Inventory-tracked and non-tracked products; zero stock, low stock, stock adjustment and concurrent stock changes.
- Product unavailable after it was added to a cart; price changed before confirmation; inactive/archived product with historical order items.
- Product enquiries and price/availability questions must not accidentally start checkout.

### Shopping and orders
- Start order; browse catalog; add multiple products; change/remove quantities; empty cart; invalid selection; session timeout/restart.
- Tenant-configured delivery zones with case-insensitive address-term matching, most-specific-term selection, ambiguity rejection, per-zone fee and minimum order; quoted fee/zone snapshots are revalidated at confirmation. When no zones are configured, delivery fee/availability remains subject to manual business confirmation; the order is flagged as fee-pending, and authorized staff can confirm the fee once, update the total, and notify the customer.
- Review subtotal/tax/discount/shipping/total; explicit YES/NO confirmation; no implicit payment collection.
- Concurrent order confirmation must not oversell; duplicate inbound event must not duplicate order or decrement stock twice.
- Customer order status, cancellation eligibility, stock release exactly once, return/refund request and human escalation.
- Business order dashboard: view, filter, search, confirm, process, ship, fulfil, cancel and notify customer.
- Failed delivery, partial fulfilment, out-of-stock after cart, manual stock correction and order history.

## Restaurant / Food scenarios

### Menu and service modes
- Menu catalog uses tenant-owned products; businesses can configure up to 12 flat add-ons per item with optional extra prices. WhatsApp lets customers select multiple add-ons, validates option indexes, recalculates totals, and stores the selected names/prices as an immutable order snapshot. Base catalog price and selected modifier prices are rechecked before order placement.
- Menu allergen notes can be maintained and shown to customers. Allergy/food-sensitivity questions are handed to staff; automation explicitly does not guarantee allergen safety, and the internal note avoids storing the customer's exact health detail. Structured dietary filters, verified ingredient/cross-contact controls, per-modifier stock and time-based availability are not yet implemented; grouped required/optional modifier sets are supported with selection limits and price snapshots.
- Sold-out items, daily specials, time-based menus (breakfast/lunch/dinner), opening/closing times and holiday closures.
- Dine-in, pickup and delivery modes; table/reservation handling where enabled; delivery areas, minimum order and estimated prep time.
- Item changes after cart selection; modifier validation; unavailable modifier; kitchen notes with safe length/format limits.

### Food ordering
- Browse menu, add multiple items, quantities and flat add-ons, review cart and confirm. Invalid/duplicate modifier selections are rejected; changed base/add-on prices stop confirmation rather than silently charging a new amount.
- Customers can remove a numbered cart line, clear the cart, or update an existing line quantity before checkout with `UPDATE 1 3` / `QTY 1 3`. Quantity edits recheck the active product/variant and tracked stock; an over-stock or unavailable selection leaves the existing cart quantity unchanged. The same product can appear on separate cart lines for different modifier/variant configurations; identical configurations aggregate into one line. Each line has a stable configuration key and is ordered distinctly in the cart summary.
- Pickup order must not demand a delivery address; delivery order must collect and validate it.
- Closed kitchen, ordering cutoff, busy/paused ordering, sold-out item and out-of-zone delivery.
- Order lifecycle: received, accepted, preparing, ready, picked up/out for delivery, delivered, rejected/cancelled.
- Customer status updates, duplicate event protection, kitchen/business notifications and human handover.
- Food order cancellation rules and refund request routing; no payment claim without a verified payment callback.
- Restaurant table reservation is distinct from staff/service appointment booking. WhatsApp collects guest count, date and time, offers available local-time slots, allocates the smallest suitable table as a short-lived pending hold, checks business hours/holidays and prevents overlapping table holds; the customer is told clearly that staff confirmation is still required. Restaurant admins can configure named tables, capacity and active/inactive status, then confirm or cancel requests from the dashboard. Confirmed reservation notifications use the durable outbox and are reconciled against Meta delivery callbacks. Expired pending holds release capacity; confirmed bookings remain blocking until cancelled or their time window ends.
- Staff confirmation/cancellation creates an idempotent notification outbox event. Automated WhatsApp notification is allowed only while automation is active and the customer-service window is open; otherwise the record is marked for an approved template or staff follow-up.
- Provider delivery callbacks reconcile notification state. A failed delivery after provider acceptance is surfaced for staff action; successful delivery is marked sent. Stale processing records move to staff review and are never blindly resent because provider acceptance may be ambiguous.
- Acceptance tests cover outbox dispatch, delivery success/failure callbacks, 24-hour template requirement, human handover, missing conversation, duplicate job execution, stale-worker recovery and inbound messages missing provider timestamps. These tests still require a successful full CI run on the current branch.

## Salon / Beauty scenarios

- Services, durations, prices, buffers, active status and optional add-on services.
- Staff profiles, service qualifications, up to eight weekly working intervals per weekday, split shifts, overnight availability, breaks, leave, one-off exceptions and overlapping schedules. Staff intervals are intersected with the business opening windows before appointment slots are offered.
- Service selection, staff preference/any staff, date, available slots, timezone/DST and booking confirmation.
- Double-booking prevention under concurrent requests; booking hold expiry; Google Calendar sync pending/unknown/failure/retry.
- Customer reschedule and confirmed-appointment cancellation through WhatsApp are supported with Calendar reconciliation; staff workflows also cover appointment lifecycle. No-show, late arrival, deposits (only if an approved payment flow exists), resource/chair constraints and walk-ins require further vertical-specific validation.
- Multiple staff/resources and service duration plus buffers; staff leaves or service deactivation after booking.
- Walk-in/manual booking entered by staff and audit trail.

## Professional Services scenarios

- Consultation/service catalogue, fixed or starting prices, quote-required services and variable duration.
- Enquiry qualification, scope questions, quote request, human review, proposal follow-up and lead status.
- Consultation booking where configured; multiple meeting types (in-person/phone/video) and location/instructions.
- Appointment availability, staff assignment, WhatsApp customer reschedule/cancel, reminders and Calendar sync. Multiple meeting types and location/instructions remain additional workflows to validate.
- No automatic promise of project price, delivery date or scope unless explicitly approved in business data.

## Clinic / Healthcare scenarios

- Clinic departments, practitioner/service directory, appointment types, clinic hours, practitioner schedules and location.
- Appointment request, practitioner preference, availability, confirmation, reschedule, cancellation, reminders and waitlist/human escalation.
- Do not diagnose, triage emergencies, recommend treatment, change medication or claim clinical availability through unsupported AI.
- Do not ask for or store symptoms, diagnosis, medication, medical history, test results or other sensitive health details in general conversation/FAQ logs.
- If patient volunteers sensitive details, avoid echoing them unnecessarily and hand over to authorized clinic staff using approved secure workflow.
- Emergency/urgent language gets a clear instruction to contact local emergency services/clinic immediately, not an automated appointment queue.
- Patient identity and appointment data have stricter role access, audit, retention and disclosure controls.
- No patient portal, prescription, medical record, lab-result or telemedicine feature may be implied unless separately implemented and security-reviewed.

## Explicit feature boundaries: initial release and post-MVP backlog

The initial-release baseline has a shared product/order model and a separate service/appointment model. Do not treat this as proof that every advanced scenario above is implemented; use the Requirements document's initial-release scope and out-of-scope section to distinguish mandatory acceptance from post-MVP ideas.

- Restaurant menu browsing currently reuses the tenant product catalogue concept; restaurant ordering has a dedicated conversation path and tests. Flat paid add-ons, grouped required/optional modifiers, allergen notes with staff escalation, pickup/delivery selection, tenant-configured delivery fee/minimum rules, and WhatsApp table-reservation requests with expiring capacity holds and staff confirmation exist. Kitchen/POS integration remains post-MVP.
- Delivery zones currently use tenant-configured address keywords (most-specific match wins) rather than geocoding or postal-code validation. If no zones are configured, delivery availability/fees are explicitly left for manual business confirmation.
- Retail variant price snapshots and independent per-variant inventory are implemented with stock rechecks, deduction and cancellation restoration. Taxes/discounts, automated returns/refunds and payment collection still require dedicated implementation/verification. Delivery fee/minimum rules have been added, but address keyword matching must be tested against each business's real service areas.
- Salon and professional-services appointment workflows share services/staff/availability/Google Calendar; vertical-specific onboarding and customer language still require verification.
- Clinic must use privacy-safe appointment/enquiry workflows. Clinical advice, triage, patient records and prescriptions are out of scope unless explicitly designed and independently reviewed.
- A business-type label or dashboard count is not evidence that a complete vertical workflow exists.

## Current implementation snapshot (evidence, not a release sign-off)

Business type is selected during public registration from four enabled options (retail, salon/beauty, restaurant/food and professional services) and can be updated later from the business profile. Clinic/healthcare is deliberately excluded from public registration and new type changes pending independent privacy, retention and clinical-safety review; existing clinic workspaces are retained only for restricted review/testing. Dashboard actions are filtered/labeled by vertical; retail and restaurant retain opening hours and holiday settings, while appointment-only cards and Google Calendar are shown only for appointment-led types. Server-side route middleware also blocks commerce routes for appointment-led businesses and appointment/staff/calendar routes for retail and restaurant tenants.


The following describes implemented initial-release workflows and advanced items that remain outside the agreed initial-release scope. A post-MVP item is not a release blocker unless it is added to the functional requirements and approved as a requirement.

- **Retail:** tenant-scoped product catalogue, inventory-aware cart, address-based checkout, duplicate-delivery protection, stock recheck/deduction, customer order status/cancellation, business order management, one-time stock restoration and return/refund request handover to staff have coverage. Product variants support price snapshots and optional independent stock with availability filtering, transactional stock rechecks, deduction and cancellation restoration; legacy variants continue to inherit parent-product stock. Automated returns/refunds, tax/discount calculations and payment processing remain gaps; delivery-zone fee/minimum calculations are implemented.
- **Restaurant:** menu currently reuses tenant products. The WhatsApp order path supports pickup/delivery selection, pickup without an address, delivery address capture, fulfillment mode, kitchen-ready/out-for-delivery statuses, customer status updates and manual return/refund escalation. Flat paid add-ons and grouped required/optional modifier sets are configurable in the catalog, selected in chat, priced in cart/confirmation and snapshotted on order items; required groups, min/max selection limits, invalid/repeated choices and stale base/add-on prices are checked before order placement. Customers can remove cart lines or clear the cart. Allergen notes are shown as business-provided information; allergy questions hand over to staff without an automated safety guarantee or copying the customer's exact health detail into the note. Restaurant admins can maintain named tables with capacity and active status, configure a tenant-wide default seating duration (30–360 minutes), and retain each reservation's calculated start/end interval. Dine-in order handling remains staff-managed; table requests use a separate reservation flow with a pending hold and explicit staff confirmation. Restaurant menu items can also carry optional 1–1440 minute preparation estimates; placed orders snapshot each item's prep estimate and store an estimated ready time based on the longest configured item estimate. The customer is told this is approximate, not guaranteed. WhatsApp reservation requests collect guest count/date/time and create expiring capacity holds pending staff confirmation; the read-only AI availability tool can list suitable tables for an exact local date/time without creating a booking. Staff confirmation/cancellation now creates an idempotent notification outbox job: an in-window WhatsApp text is queued, while a closed 24-hour window requires an approved template and handed-over/missing conversations require staff follow-up. Meta sent/delivered/read callbacks now reconcile the outbox to sent, while provider failure moves it to staff follow-up; the dashboard status is therefore distinct from mere queueing. Shared product variants and independent variant stock are supported, while advanced restaurant-specific menu behavior remains a post-MVP validation item. Per-modifier stock, structured dietary filters, verified cross-contact controls and time-based menus are post-MVP enhancements. Out-of-window notifications require a configured approved Meta template; unsupported sends are held for staff follow-up. The WhatsApp reservation flow now shows up to five available local-time slots after the guest count/date are collected; customers select a numbered slot (or its exact time), and availability is checked again before creating the short-lived pending hold. Listing suggestions does not create a hold; kitchen/POS integration, automated rejection/refunds and payment processing are post-MVP or explicitly out of scope for the initial release.
- **Salon / Beauty:** service/staff scheduling, availability, appointment holds, lifecycle, customer WhatsApp rescheduling/cancellation, reminders, business hours/holidays and Google Calendar integration have existing tests. Salon add-ons, resource/chair constraints and walk-ins are post-MVP; deposits require a separately approved payment scope.
- **Professional Services:** shared service/consultation appointment workflow, FAQ/knowledge, human handover and calendar integration exist. WhatsApp enquiry qualification, tenant-scoped lead inbox, immutable proposal revisions, manager approval, 24-hour-window/template-aware delivery, explicit customer accept/decline, and Meta delivery-status audit are implemented and covered by the passing consolidated CI. Project follow-up and multiple meeting-type/location workflows are post-MVP enhancements.
- **Clinic:** only the shared service/appointment foundation exists. Clinic conversation, appointment and patient-picker access is now scoped to the assigned practitioner for staff while managers/admins retain supervisory access; appointment creation also checks assigned patient and practitioner. Emergency/medication advice is handed to staff. Sensitive-message minimization/redaction, retention controls, comprehensive clinical-intent boundaries and secure patient workflows are not yet proven. Clinic/healthcare is excluded from initial-release public registration and new business-type changes. It remains restricted to review/testing and must not be marketed as clinically safe or production-ready until independent privacy, retention and clinical-safety gates pass.

The internal Junction Systems tenant has regression coverage for dashboard, products, FAQs, appointment holds, conversation handover, booking intent, retail order placement and order management. Restaurant pickup/delivery, add-on pricing, cart removal, allergen escalation and clinic safety have dedicated regression tests. WhatsApp customer appointment rescheduling/cancellation, Roman Urdu commerce escalation, and conversation label assignment/filtering are covered. Consolidated CI run #2934 passed on exact head `ff9029d207fd8bfabb32ef8edeca287152deaa93`; SQLite 604 passed / 5 skipped and PostgreSQL 608 passed / 1 skipped, with migrations, frontend build, dependency audits and Hostinger package/security checks. This is automated verification, not live-provider or production sign-off.

## Required test strategy

For every supported vertical, run:
1. Setup/profile validation and relevant/irrelevant navigation visibility.
2. Primary happy path end-to-end.
3. Invalid input, unavailable inventory/slot, closed hours and expired session.
4. Cancellation/reschedule/return/refund paths where applicable.
5. Duplicate webhook/idempotency and concurrent update tests.
6. Tenant isolation and role authorization.
7. Provider failure and human handover.
8. English, Urdu and Roman Urdu intent tests.
9. SQLite and PostgreSQL 16 CI, migration rollback/replay, frontend build and dependency audits.

Release status remains NOT READY if an initial-release functional requirement is unimplemented, automated acceptance evidence is missing/failing, or a required live-provider/release gate is unresolved. Post-MVP items above do not block the agreed initial release.
