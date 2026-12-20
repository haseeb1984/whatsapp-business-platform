<?php
return [
    'customer_deletion' => [
        // Defaults to APP_KEY for backward compatibility. Set a dedicated stable secret to rotate,
        // and retain the previous APP_KEY in CUSTOMER_DELETION_HMAC_PREVIOUS_KEYS until tombstones expire.
        'identifier_hmac_key' => env('CUSTOMER_DELETION_HMAC_KEY', env('APP_KEY')),
        'identifier_hmac_previous_keys' => array_values(array_filter(array_map('trim', explode(',', (string) env('CUSTOMER_DELETION_HMAC_PREVIOUS_KEYS', ''))))),
    ],
    'meta' => ['app_id' => env('META_APP_ID'), 'app_secret' => env('META_APP_SECRET'), 'embedded_signup_config_id' => env('META_EMBEDDED_SIGNUP_CONFIG_ID'), 'embedded_signup_token_lifetime_days' => (int) env('META_EMBEDDED_SIGNUP_TOKEN_LIFETIME_DAYS', 60), 'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'), 'graph_api_version' => env('META_GRAPH_API_VERSION'), 'appointment_reminder_template' => env('META_APPOINTMENT_REMINDER_TEMPLATE', 'appointment_reminder'), 'appointment_reminder_language' => env('META_APPOINTMENT_REMINDER_LANGUAGE', 'en_US')],
    'groq' => [
        'model' => env('GROQ_MODEL'),
        'base_url' => env('GROQ_BASE_URL', 'https://api.groq.com/openai/v1'),
        'timeout' => (int) env('GROQ_TIMEOUT', 15),
        'rate_limit_cooldown_seconds' => (int) env('GROQ_RATE_LIMIT_COOLDOWN_SECONDS', 60),
        'usage_retention_days' => (int) env('AI_USAGE_RETENTION_DAYS', 90),
        'daily_request_limit' => (int) env('AI_TENANT_DAILY_REQUEST_LIMIT', 0),
        'daily_token_limit' => (int) env('AI_TENANT_DAILY_TOKEN_LIMIT', 0),
        'alerts' => [
            'emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('PLATFORM_ALERT_EMAILS', ''))))),
            'email_cooldown_minutes' => (int) env('PLATFORM_ALERT_EMAIL_COOLDOWN_MINUTES', 30),
            'provider_min_attempts' => (int) env('AI_PROVIDER_ALERT_MIN_ATTEMPTS', 10),
            'provider_success_rate_percent' => (float) env('AI_PROVIDER_SUCCESS_RATE_ALERT_PERCENT', 90),
            'provider_avg_latency_ms' => (int) env('AI_PROVIDER_AVG_LATENCY_ALERT_MS', 3000),
            'rate_limit_count' => (int) env('AI_RATE_LIMIT_ALERT_COUNT', 5),
            'queue_oldest_age_minutes' => (int) env('QUEUE_OLDEST_AGE_ALERT_MINUTES', 10),
            'failed_jobs_24h' => (int) env('FAILED_JOBS_ALERT_COUNT_24H', 5),
        ],
    ],
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_REDIRECT_URI'),
        'authorization_url' => env('GOOGLE_AUTHORIZATION_URL', 'https://accounts.google.com/o/oauth2/v2/auth'),
        'token_url' => env('GOOGLE_TOKEN_URL', 'https://oauth2.googleapis.com/token'),
        'revoke_url' => env('GOOGLE_REVOKE_URL', 'https://oauth2.googleapis.com/revoke'),
        'api_base_url' => env('GOOGLE_CALENDAR_API_BASE_URL', 'https://www.googleapis.com/calendar/v3'),
        'userinfo_url' => env('GOOGLE_USERINFO_URL', 'https://www.googleapis.com/oauth2/v2/userinfo'),
    ],
];
