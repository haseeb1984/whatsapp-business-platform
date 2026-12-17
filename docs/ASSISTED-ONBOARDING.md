# Assisted onboarding and checkout

## 1. Commercial separation

- A subscription is the recurring Junction WA product charge.
- Assisted onboarding is an optional, separate, one-time service purchase.
- Self-service is the default and has no assisted-onboarding fee. It does not mean the subscription itself is free.
- Third-party usage charges (Meta WhatsApp, Groq, email/SMTP and any applicable Google services) remain the customer's responsibility under the customer's own provider accounts.
- Never include an onboarding fee in a subscription renewal invoice.

## 2. Registration checkout

- Public registration offers active, public subscription plans and their available monthly/yearly billing cycles.
- A customer may optionally select one active assisted-onboarding package during registration.
- When no package is selected, registration follows the self-service path and must not create an onboarding request or onboarding invoice line.
- When a package is selected, collect the required contact phone number and explicit contact consent; do not collect these fields as a condition of self-service registration.
- Validate that the subscription plan, billing cycle, onboarding package and currencies are valid at submission time.
- Create the user, tenant, owner membership, pending subscription, optional onboarding request, immutable price/package snapshots, invoice line items and audit event in one database transaction.
- If any validation or persistence step fails, no partial account, subscription, onboarding request or invoice may remain.
- If both subscription and onboarding are selected, the initial invoice contains separate recurring-subscription and one-time-onboarding line items. Each line retains its own description, amount and currency.

The public assisted-onboarding enquiry form is a contact/request workflow only; it does not collect payment, issue an invoice or mark a fee paid. A customer purchase must be created through registration checkout or the authenticated Billing page.

## 3. Buying onboarding later

- A tenant that initially chooses self-service can independently purchase an active onboarding package later from Billing.
- This creates a separate one-time invoice; it must not create, replace, extend or change the tenant's subscription.
- Prevent duplicate pending/paid onboarding purchases where the same request or invoice is already outstanding.
- Snapshot the package name, fee and currency on the request and invoice so later package edits do not change an existing purchase.
- Contact details are required only when the customer explicitly chooses assisted onboarding and consents to contact.

## 4. Manual payment and invoice review

- Payments are manual. Do not integrate or imply an automatic payment gateway.
- Customers submit a supported payment method, transaction reference and payment proof against an invoice they own.
- Receipt files are private, validated by file type/size, and must never be publicly addressable.
- Reject duplicate transaction references and a second pending proof for the same invoice.
- Recheck invoice ownership, invoice state and payment-method availability inside the transaction that records proof.
- Platform billing staff approve or reject submitted payment proofs and can record an auditable review note.
- The assisted-onboarding operations screen may update delivery status, schedule and internal notes only. It cannot mark a fee paid or waived; payment status is read-only there and changes only through the linked invoice's payment review.
- Rejected payments leave the invoice unpaid and allow the customer to retry with a new transaction reference.
- Approving an initial subscription invoice activates its pending subscription. Approving a renewal invoice extends the existing subscription period using its original billing anniversary.
- Approving an onboarding invoice updates only its linked onboarding request/payment state; it must not activate or renew a subscription.
- Enforce tenant ownership across invoice, payment, and subscription relationships; reject mismatched cross-tenant references without partial state changes.

## 5. Subscription lifecycle

- Monthly and yearly subscription cycles are supported where the plan has a configured price.
- Renewal dates use a stable billing anchor. Short months use their last valid day (for example, a January 31 monthly anchor falls on February's last day and returns to March 31); leap-year annual anchors are handled safely.
- Delayed renewal payment must preserve the original billing anniversary rather than shifting it to the payment date.
- The scheduled billing processor creates at most one open renewal invoice per subscription and marks unpaid invoices overdue after their due date.
- Customers may schedule cancellation at the end of the already-paid period. Access remains during that paid period; cancellation prevents the next renewal.
- A scheduled cancellation is finalized at period end and must not generate a renewal invoice.
- A pending subscription cannot be activated by an unrelated invoice or another tenant's payment.
- No partial payments are supported unless separately specified and implemented.

## 6. Onboarding package administration

- Platform billing administrators manage package availability, name, description, price, currency and ordering.
- Existing requests and invoices retain their original package/price snapshots when an administrator later edits or disables a package.
- Package changes must not retroactively change an already-issued invoice.

## 7. Credential and privacy rules

- Never request provider passwords, API keys, Meta tokens, SMTP passwords or Google refresh tokens in the onboarding form, email or WhatsApp.
- Provider credentials are configured through the tenant's protected integration settings and OAuth flows.
- Contact details are collected only when needed for a selected assisted-onboarding package and with explicit contact consent.
- Billing audit records must not contain payment credentials, receipt contents, provider secrets or unnecessary personal data.

## 8. Acceptance coverage

The checkout feature is not complete based on the happy path alone. Tests must cover registration rollback, subscription and onboarding line-item separation, self-service signup, later onboarding purchase, duplicate purchase/proof prevention, inactive payment methods, payment approval/rejection, cross-tenant mismatch rejection, renewal idempotency, monthly/yearly anniversary behavior, delayed renewal payment, cancellation at period end and private receipt handling.
