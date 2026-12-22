# Meta WhatsApp Embedded Signup v4 setup

This integration uses Meta's current WhatsApp Embedded Signup v4 flow. It does not use the deprecated v2/v3 examples.

## Meta app prerequisites

1. Complete Meta's Tech Provider onboarding for the Junction Systems app. Embedded Signup requires Tech Provider or Solution Partner status; app roles alone are only sufficient for development/testing.
2. In Meta App Dashboard, configure Facebook Login for Business > Settings > Client OAuth settings:
   - Client OAuth Login: enabled
   - Web OAuth Login: enabled
   - Enforce HTTPS: enabled
   - Embedded Browser OAuth Login: enabled
   - Strict Mode for Redirect URIs: enabled
   - Login with the JavaScript SDK: enabled
3. Add the production HTTPS domain (for example, `wa.juncsys.com`) to Allowed Domains and Valid OAuth Redirect URIs.
4. Under Facebook Login for Business > Configurations, create a configuration from the **WhatsApp Embedded Signup Configuration With 60 Expiration Token** template. Choose only the WhatsApp assets and permissions Junction WA needs. Save the configuration ID.
5. In Webhooks, subscribe the WhatsApp Business Account object to at least `account_update` and `messages`. The app's callback URL is `https://YOUR_DOMAIN/api/webhooks/meta/whatsapp`. The configured webhook verify token and app secret must match the deployment environment.
6. Complete Meta App Review / required advanced access before offering signup to businesses outside the app's allowed test roles.

## Environment

Set these values in the server environment; never expose the app secret to the browser:

```dotenv
META_APP_ID=your_meta_app_id
META_APP_SECRET=your_meta_app_secret
META_EMBEDDED_SIGNUP_CONFIG_ID=your_facebook_login_for_business_config_id
META_EMBEDDED_SIGNUP_TOKEN_LIFETIME_DAYS=60
META_GRAPH_API_VERSION=v27.0
META_WEBHOOK_VERIFY_TOKEN=your_random_webhook_verify_token
```

The app ID and configuration ID are passed to the browser. The app secret remains server-side. Keep the Graph API version aligned with the version supported by your Meta app and the Facebook JavaScript SDK.

After changing server environment values, clear Laravel's cached configuration (for example, `php artisan config:clear`, then rebuild config cache if used).

## Business admin onboarding flow

1. Business admin enters a new six-digit WhatsApp two-step verification PIN. Do not reuse a banking/ATM PIN.
2. The browser launches Facebook Login for Business using the configured v4 `config_id`, `response_type: code`, and `override_default_response_type: true`.
3. The browser captures the `WA_EMBEDDED_SIGNUP` session event and the exchangeable code. It sends the code, WABA ID, phone number ID, and PIN to the authenticated, tenant-scoped endpoint immediately. Meta's exchange code expires after 30 seconds.
4. The server exchanges the code using the app secret, verifies the phone number belongs to the returned WABA, subscribes the Junction Systems app to that WABA, and registers the phone number with the supplied PIN.
5. Only after all provider checks succeed does Junction WA store the encrypted business token and activate the connection. The PIN and temporary code are never persisted.
6. If an `account_update` webhook arrives before the connection has been saved, it is quarantined as unmatched and reconciled after successful signup. Ambiguous WABA-to-tenant matches remain quarantined to protect tenant isolation.
7. The business customer must add their own payment method in WhatsApp Manager before the account is fully ready for live messaging. Meta's charges remain associated with the customer's own WABA/payment arrangement.

## Fallback

The existing manual connection form remains available for customers who already have a suitable system-user access token. It still encrypts the token, verifies phone/WABA ownership, subscribes the app, and requires explicit activation after verification.

## Production validation checklist

- Test with an app admin/developer account and a real test business asset.
- Confirm the Meta callback receives signed `account_update` and `messages` webhooks.
- Confirm WABA billing/payment method belongs to the customer.
- Confirm phone registration and two-step PIN status in WhatsApp Manager.
- Send and receive a real test message only after the business explicitly approves live traffic.
