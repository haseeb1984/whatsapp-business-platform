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

- Self-service registration and integration configuration remain available without an assisted setup fee.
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
- Do not charge or create a payable transaction automatically just because a tenant registers or selects a package.
- Until an approved payment method is integrated, setup fees may be recorded as manually invoiced/offline-paid by an authorized operator; the payment state must be explicit and auditable.
- No paid third-party plan, paid API usage, Meta live traffic or other billable activation without the relevant approval.
- Keep Junction WA subscription revenue, one-time onboarding revenue, and client-owned provider expenses in separate ledger/reporting categories.
