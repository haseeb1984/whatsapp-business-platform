# Platform operational alert delivery

The platform evaluates five threshold alerts through one shared service used by both the operations dashboard and the scheduler:

- AI provider success rate below its configured minimum (after the minimum sample size).
- Elevated seven-day average AI provider latency.
- Repeated Groq rate limits during the previous 24 hours.
- An eligible, unreserved queue job or a reservation that has expired under the active queue connection's `retry_after` setting, older than the configured backlog threshold.
- Repeated failed jobs during the previous 24 hours.

## Optional email delivery

Email delivery is disabled unless `PLATFORM_ALERT_EMAILS` contains one or more comma-separated recipient addresses:

```dotenv
PLATFORM_ALERT_EMAILS=ops@example.com,oncall@example.com
PLATFORM_ALERT_EMAIL_COOLDOWN_MINUTES=30
```

The cooldown is clamped to 1–1,440 minutes. Each alert code is deduplicated independently for each recipient using the configured cache store's atomic `add` operation. If queue dispatch fails, the cooldown claim is released so a later scheduler run can retry.

Notifications are queued and contain only the alert title, severity, measured threshold detail and alert code. They do not include queue payloads, exception bodies, provider prompts/completions, credentials or customer data.

## Scheduled delivery and operational requirements

The `platform:send-operational-alerts` command evaluates thresholds and queues active alerts. It is scheduled every minute with overlap protection, so alerts no longer depend on an operator opening the dashboard. The dashboard uses the same evaluator and delivery service; it remains the source of truth for current alert state.

Hostinger must run Laravel's scheduler (for example, `php artisan schedule:run` every minute). Actual email delivery also requires valid Laravel mail configuration and a working queue worker. The default development mailer is `log`; production SMTP and the scheduler/worker cadence must be verified during the Hostinger staging rehearsal.

No production SMTP configuration, recipient list, deployment or live email has been changed or tested by this repository change.
