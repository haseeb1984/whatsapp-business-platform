# Commercial Model and Client Onboarding

## 1. Account ownership (Bring Your Own Provider)

Each business workspace owns its external provider accounts and pays those providers directly:

| Capability | Account owner | Usage payer |
|---|---|---|
| Groq AI | Client business | Client business |
| SMTP / transactional email | Client business | Client business |
| Google Calendar | Client's Google account, connected through Junction Systems' central OAuth app | Client business if the selected Google/service plan incurs a charge |
| WhatsApp | Client's WABA and phone number, connected through Junction Systems' central Meta Developer App | Client's own WABA/payment arrangement for applicable Meta messaging charges |
| Junction WA hosting and central database | Junction Systems | Junction Systems |

Junction Systems' central Meta Developer App is the shared integration application, not the owner of each client's WABA. Verify the client's billing arrangement before enabling live WhatsApp traffic. Do not assume the payer is correct simply because Embedded Signup completed.

## 2. Self-service and assisted setup

- Self-service registration and integration configuration remain available without an assisted setup fee. The Junction WA subscription charge is separate; no assisted-onboarding fee is added unless the customer explicitly selects a package.
- Clients who need help can purchase a one-time **Onboarding & Setup Fee**.
- Junction Systems staff may configure the client's own accounts with explicit authorization. Prefer provider OAuth and protected credential forms; do not collect API keys/passwords in plain WhatsApp messages or email.
- Verify each integration, document the handover, and revoke temporary staff access when setup is complete.
- Provider subscriptions and usage remain the client's responsibility even when Junction Systems performs setup.

## 3. Initial one-time onboarding packages

| Package | Initial scope | One-time fee |
|---|---|---:|
| Basic | Business profile, FAQs/approved knowledge, Groq connection and basic automation configuration | PKR 2,000 |
| Standard | Basic plus SMTP, Google Calendar and WhatsApp connection setup and verification | PKR 3,500 |
| Complete | Standard plus products/services or service catalog, workflows, staff setup and end-to-end testing | PKR 5,000 |

These are launch defaults, not hard-coded permanent prices. Platform Owner must be able to edit package name, description/scope, amount, currency, active status and display order from the Platform Owner dashboard. Public pricing and registration/onboarding screens must read active package data from the database.

The fee is one-time per selected onboarding package. It is separate from recurring subscription charges and third-party provider usage. Self-service setup has no assisted setup fee. Any work outside the selected package requires a separately approved quotation.

## 4. Payment and activation controls

- Do not activate a payment gateway or process live customer payments without explicit approval.
- When a customer explicitly selects a subscription plan, create an unpaid initial subscription invoice with an immutable plan/price/currency snapshot. If the customer also selects assisted onboarding, add it as a separate one-time line item on the same initial invoice.
- When a customer chooses self-service, do not create an onboarding request or onboarding fee line item. The subscription charge remains separate from the optional setup service.
- A customer who later wants assistance can purchase an active onboarding package from Billing. This creates a separate one-time invoice and must not replace, extend or change the subscription.
- Creating an invoice does not process or capture a payment. The customer submits a manual payment proof against the invoice; an authorized Platform Owner reviews and approves or rejects it.
- The subscription activates only after the initial subscription invoice is approved. A renewal invoice is generated seven days before the subscription's billing anniversary, is due by the end of the current paid period, and requires the same manual payment review. Approval before expiry extends from the existing period end, preserving the original monthly/yearly anniversary.
- An onboarding request's payment status is controlled by the linked invoice payment review. The onboarding operations screen can update service-delivery status and notes but cannot mark a fee paid or waived.
- An onboarding fee is never recurring and must not appear on subscription renewal invoices.
- No paid third-party plan, paid API usage, Meta live traffic or other billable activation without the relevant approval.
- Keep Junction WA subscription revenue, one-time onboarding revenue, and client-owned provider expenses in separate ledger/reporting categories.

## 5. Subscription entitlement and billing-only access

- A customer workspace has full application access only while a subscription has a paid period in force: status is active, past_due or cancelled and its paid-through date has not passed. A pending initial subscription never grants application access.
- Before the first subscription payment is approved, and after a paid period expires without an approved renewal, customer members are restricted to Billing. Billing remains available to the business admin for invoice history, payment-proof submission and optional one-time onboarding purchases.
- A rejected payment does not activate or extend a subscription. The customer remains in Billing and may submit a corrected payment proof against a payable invoice.
- A cancellation scheduled during an active paid period stops future renewal but does not shorten the already-paid period. Any unpaid/overdue renewal invoice is voided; cancellation is blocked while a submitted renewal payment proof is awaiting review. Full access remains until the paid-through date; after that, Billing-only access applies. A past-due subscription can be cancelled immediately, which voids its unpaid renewal invoice.
- The first-party Junction Systems workspace is exempt from customer subscription entitlement checks.
- Outbound WhatsApp delivery workers must re-check subscription entitlement immediately before contacting Meta; blocking browser routes alone is not sufficient.
- Tenant suspension remains a separate, stronger control and blocks tenant access regardless of subscription payment.

## 6. Junction Systems as a first-party workspace

Junction Systems operates its own dedicated internal workspace in Junction WA using the same business product, tenant context, integrations and workflows as external customers. It is a first-party tenant, not a separate deployment or an administrative shortcut into customer data.

- The internal workspace is provisioned by an authorized Platform Owner and has explicit business-admin membership for approved Junction Systems users.
- It is exempt from customer subscription charges and one-time onboarding/setup fees. Do not generate customer invoices or treat its exemption as a discount code available to other tenants.
- Junction Systems owns and pays for its own Groq, SMTP, Google Calendar and WhatsApp provider usage. Central hosting/database costs remain platform operating expenses.
- Report its AI, messaging, email and calendar usage as internal operating costs, separately from external customer revenue and customer usage metrics.
- The internal workspace is protected from ordinary customer suspension/deletion and billing-delinquency workflows. Exceptional changes require explicit, audited Platform Owner authorization.
- Access to its business records requires normal active workspace membership. Platform Owner privileges do not automatically confer access to its conversations, contacts, credentials or other business content.


## 7. Subscription resource limits

Plan limits are stored in the immutable subscription snapshot so later edits to a public plan do not silently change an existing customer's entitlements. A positive integer is a cap; an omitted or zero value means unlimited for that dimension.

Supported limits:
- `ai_requests_per_day`: maximum AI requests reserved per tenant per day.
- `ai_tokens_per_day`: maximum AI tokens reserved per tenant per day.
- `whatsapp_connections`: maximum WhatsApp connections in the tenant workspace.
- `whatsapp_messages_per_month`: maximum outbound WhatsApp messages created during the calendar month in the business timezone.
- `team_members`: maximum active user memberships plus unexpired pending invitations.
- `appointments_per_month`: maximum active temporary holds and confirmed/calendar-pending bookings created during the business-local calendar month.

Team-seat accounting includes every active tenant user membership (including the business administrator) and every unexpired, unaccepted, unrevoked invitation. An invitation reserves its seat when issued; accepting it converts that reservation into an active membership rather than consuming a second seat. Expired, revoked or accepted invitations do not reserve seats. Staff scheduling profiles without a user membership are not seats. Seat reservation and acceptance serialize on the tenant row to prevent concurrent over-allocation. The Junction Systems internal workspace is exempt from customer plan limits. Appointment quota uses the tenant's business-local calendar month and reserves capacity for unexpired `pending_hold` appointments plus `calendar_pending` and `confirmed` appointments. Expired temporary holds, failed appointments and cancelled appointments release capacity. Reservation checks execute while the tenant row is locked in the same booking transaction, preventing concurrent bookings from exceeding the cap.

Monthly WhatsApp message quota counts outbound messages only, including pending, sending, successfully sent/delivered/read, and unknown provider outcomes. Pending requests reserve capacity before queue delivery so concurrent sends cannot exceed the plan cap. A definitively rejected/failed message releases its reservation. Inbound messages, internal-workspace traffic and failed sends do not count. The period follows the tenant's business timezone and resets at the start of its calendar month. The tenant row lock serializes quota reservations across conversations.
