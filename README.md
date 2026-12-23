# WhatsApp Business Platform

A reusable multi-tenant WhatsApp Business automation platform using the official Meta WhatsApp Business Cloud API.

## Current implementation status

**Foundation and tenancy:** Laravel 13 / React 19 / TypeScript / Inertia application, registration/login, password recovery, email verification, multi-workspace switching, tenant context, role authorization and fail-closed tenant-owned model scoping are implemented. The fail-closed tenant concern covers all 22 tenant-owned models currently present; tenant-aware composite foreign keys, bulk-write protection and background-job tenant-context lifecycle checks are implemented. The staff-role denial matrix now covers the major business configuration, booking, inbox, WhatsApp and Calendar route groups; future routes must add equivalent negative tests.

**Business configuration:** Tenant-scoped business profile, timezone/locale, weekly hours, holidays/special hours, services/pricing, staff and assignments, staff schedules/exceptions, booking policies and FAQ management are implemented.

**WhatsApp and automation:** Official Meta Cloud API connection setup, encrypted credentials, phone/WABA verification, signed and idempotent webhooks, retryable event processing, encrypted messages, delivery-status correlation, policy-aware text sending, approved template catalog synchronization and approved-template sending are implemented. Outbound text/template messages are persisted through a transactional outbox and delivered by queued workers after the creation transaction commits; duplicate-job claiming, pending recovery, stale-send reconciliation and explicit unknown outcomes are covered by tests. The Groq FAQ assistant uses published FAQ evidence, deterministic business facts and safe human handover; unsupported questions are not answered with invented facts.

**Inbox and booking:** Tenant-scoped inbox, staff assignment/takeover, manual replies, internal notes and automation pause/resume are implemented. Booking includes timezone-aware availability, staff/service eligibility, temporary holds, Google FreeBusy, calendar-backed confirmation/cancellation, WhatsApp booking conversations, reminder scheduling, approved-template reminders outside the 24-hour window, delivery-state tracking, rescheduling and recovery for ambiguous Calendar outcomes.

**Google Calendar and dashboards:** OAuth with state/PKCE, encrypted token storage, refresh/revocation, writable calendar selection, per-staff mappings, FreeBusy and event reconciliation are implemented. Business and platform-admin dashboards, tenant usage summaries, audit history, tenant search and CSV export are implemented.

**Commerce and vertical workflows:** Retail and restaurant tenants have tenant-scoped catalogues, WhatsApp cart/order intake, product variants/modifiers, inventory movement history, delivery/pickup rules and staff order management. Salon/beauty uses the appointment workflow; professional services adds qualified leads and manager-approved proposal delivery. Clinic/healthcare remains excluded from public onboarding pending separate privacy, retention and clinical-safety review. Advanced kitchen/POS, automated refunds and other explicitly deferred workflows are not represented as complete.

**Billing and onboarding:** Self-service registration is separate from optional one-time assisted setup. Subscription and onboarding invoices use manual payment-proof submission and platform-owner verification. Renewal invoices are issued seven days before the subscription anniversary, due at the paid-period end, and reconciled every five minutes; cancellation voids unpaid renewal invoices, and past-due subscriptions can be cancelled immediately. No payment gateway or automatic third-party payment collection is enabled.

**Production acceptance still pending:** Actual Neon connection/TLS and migration rehearsal, Hostinger plan/runtime and cron validation, live Meta and Google account validation, penetration/abuse and load testing, browser performance profiling, deployment rehearsal, backup/restore drill and Meta production onboarding. Composer and npm lockfiles are committed, and CI uses reproducible locked installs; this does not replace live infrastructure validation.

**Current repository state (2026-12-23):** PR #88 (`feat: complete onboarding package configuration and snapshots`) is merged into `main` at `a4cac972e9c00e74672b75b67b0b35a680c8bf4d`. The active work branch is `audit/inbound-ordering`; these are the only two branches. PR #88's exact-head CI run [51364810444](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/51364810444) passed SQLite and PostgreSQL 16 feature suites, migration rollback/replay on both engines, Neon PDO configuration, frontend dependency audit/build/page-chunk checks, Hostinger packaging/security checks, and PHP dependency audit. Post-merge main CI run [51365771225](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/51365771225) is the release-commit check; consult its live status before treating the merged main commit as fully CI-verified. This is automated repository verification, not proof of live Hostinger, Neon, Meta or Google production readiness.

**Hostinger packaging:** The package workflow can be started manually with `workflow_dispatch`, or by changing `.github/hostinger-package-request.txt` on `main`. The former `release/core-checkout-integrated` branch is no longer part of the active two-branch workflow. Update that marker only after the owner asks for a fresh package. Ordinary code commits and PR updates never generate ZIP artifacts. The request marker is created only for an explicitly requested build and is excluded from the uploaded archive with the rest of `.github/`. The package targets `public_html/` as the document root and internally rewrites requests into Laravel's `public/` directory. This package build does not deploy to Hostinger or verify its live PHP/PDO/Neon runtime.

## Approved stack

- Backend: Laravel 13, PHP 8.3+
- Frontend: React 19, TypeScript, Inertia.js, Vite and Tailwind CSS
- Database: Neon PostgreSQL
- Queue: Laravel database queue, processed in bounded cron-triggered batches on Hostinger shared hosting
- AI: Groq through a provider-independent adapter (grounded FAQ selection and queued inbound reply orchestration implemented)
- Messaging: Official Meta WhatsApp Cloud API only
- Calendar: Google Calendar API (OAuth, FreeBusy, event create/delete and booking confirmation/cancellation orchestration implemented)
- Hosting: Hostinger Business
- Vercel: explicitly excluded

Redis, Docker, WebSockets and always-running queue workers are not assumed to be available on Hostinger Business shared hosting.

## Commercial model

Each tenant brings its own Groq key, SMTP account, Google Calendar account and WhatsApp Business Account. Junction Systems owns the central Meta Developer App, while applicable WhatsApp message charges remain payable through the client's own WABA billing arrangement. Self-service setup is free; assisted onboarding is a one-time fee with launch defaults of PKR 2,000 / 3,500 / 5,000, configurable by the Platform Owner. See [Commercial Model](docs/COMMERCIAL-MODEL.md). No payment gateway, paid plan or live WhatsApp traffic is activated without explicit approval.

## Product goal

One application and one codebase serve multiple independent businesses. Each tenant configures its own WhatsApp connection, business profile, FAQs, services, staff, calendars, hours, policies and users. Onboarding is configuration-driven; separate bot codebases or deployments are not required. Public self-service registration and assisted-onboarding requests currently offer retail, salon/beauty, restaurant/food and professional services. Clinic/healthcare is excluded from both flows and from new business-type changes until its privacy, retention and clinical-safety review is accepted.

## Documentation

| Document | Purpose |
|---|---|
| [Requirements](docs/REQUIREMENTS.md) | Product scope and acceptance requirements |
| [Commercial model](docs/COMMERCIAL-MODEL.md) | Client-owned providers, billing separation and onboarding packages |
| [Architecture](docs/ARCHITECTURE.md) | Components, deployment topology and runtime constraints |
| [Database](docs/DATABASE.md) | Tenant model, entities, constraints and indexes |
| [WhatsApp](docs/WHATSAPP.md) | Meta webhooks, signatures, idempotency and messaging |
| [AI](docs/AI.md) | Groq abstraction, grounded FAQ and safe tool execution |
| [Booking and Calendar](docs/BOOKING-CALENDAR.md) | Availability, appointment lifecycle and reconciliation |
| [Security](docs/SECURITY.md) | Tenant isolation, secrets and privacy |
| [Deployment](docs/DEPLOYMENT.md) | Hostinger + Neon deployment |
| [Roadmap](docs/ROADMAP.md) | Milestones and acceptance gates |
| [Go-live checklist](docs/GO-LIVE-CHECKLIST.md) | Evidence-based production acceptance, cutover, rollback and handover checklist |

## Local development setup

Prerequisites: PHP 8.3+, Composer, Node.js 22+, npm, and a PostgreSQL database. The app can use SQLite for isolated tests, but Neon PostgreSQL is the intended application database.

1. Install PHP dependencies:

   ```bash
   composer install
   ```

2. Create the local environment file and key:

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

3. Configure `DB_URL` with your Neon connection string and keep `DB_SSLMODE=require`. Never commit the connection string.

4. Install and build frontend dependencies:

   ```bash
   npm ci
   npm run build
   ```

5. Run database migrations:

   ```bash
   php artisan migrate
   ```

6. Start the local development server:

   ```bash
   php artisan serve
   ```

Open `http://127.0.0.1:8000`. New users can register an account and create an initial business workspace; existing users can sign in. The application includes tenant-scoped business configuration, inbox, booking, Calendar integration and business/platform operations dashboards. Business profile, weekly hours, holidays, services, staff, FAQs, WhatsApp, conversations, appointments and Google Calendar settings are available from its links.

## Verification

GitHub Actions is the source of truth for the full verification pipeline:

- Composer manifest validation and dependency installation
- PHP feature suites on SQLite and PostgreSQL 16
- Full migration rollback and replay on both database engines
- Composer and frontend production dependency audits
- Vite production build and lazy-loaded Inertia page-chunk manifest guard
- Scheduler regression coverage for minute cadence and overlap protection

The PR #88 exact-head verification passed on `9adb305cc7c110d46096302df76842fe35935b00`; the merged `main` commit is `a4cac972e9c00e74672b75b67b0b35a680c8bf4d` and has its own post-merge run [51365771225](https://github.com/haseeb1984/whatsapp-business-platform/actions/runs/51365771225). For future changes, verify that the successful run belongs to the exact commit being reviewed; a green run for an earlier SHA does not validate a newer commit.

Before a production deployment, configure the required environment variables and run `php artisan platform:preflight --strict`. This checks configuration presence and runtime assumptions without printing secrets; it does not validate live Meta/Google credentials or prove Neon connectivity.

## Development principles

1. Use official APIs only; never automate WhatsApp Web.
2. Enforce tenant isolation on every request, job, query and integration.
3. Never invent business facts, prices, policies, availability or booking confirmations.
4. Never confirm a booking until calendar synchronization and local persistence succeed.
5. Persist inbound webhook events before acknowledging them; deduplicate retries.
6. Human handover is a hard automation gate.
7. Keep integrations behind interfaces and make failures observable.
8. No paid services or plan upgrades without explicit approval.
9. Keep documentation aligned with implemented behavior; label planned work clearly.

## Hostinger shared-hosting constraints

The initial runtime uses short HTTP requests and bounded database-queue processing invoked by cron. Cron-based processing introduces response latency and has finite throughput; it is not equivalent to a persistent worker. Load and latency testing will determine whether the Hostinger plan can meet the agreed operating requirements. Any VPS or paid infrastructure change requires approval.

The actual Hostinger plan limits, PHP extensions, cron frequency, outbound connectivity, and Neon account limits must be verified before production deployment.
