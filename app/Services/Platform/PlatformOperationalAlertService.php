<?php

namespace App\Services\Platform;

use App\Notifications\PlatformOperationalAlertNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

class PlatformOperationalAlertService
{
    /**
     * @return array<int, array{code:string,severity:string,title:string,detail:string}>
     */
    public function evaluate(): array
    {
        $config = config('services.groq.alerts', []);
        $minimumAttempts = max(1, (int) ($config['provider_min_attempts'] ?? 10));
        $successThreshold = max(0, min(100, (float) ($config['provider_success_rate_percent'] ?? 90)));
        $latencyThreshold = max(1, (int) ($config['provider_avg_latency_ms'] ?? 3000));
        $rateLimitThreshold = max(1, (int) ($config['rate_limit_count'] ?? 5));
        $queueAgeThreshold = max(1, (int) ($config['queue_oldest_age_minutes'] ?? 10));
        $failedThreshold = max(1, (int) ($config['failed_jobs_24h'] ?? 5));
        $alerts = [];

        if (Schema::hasTable('ai_usage_events')) {
            $health = DB::table('ai_usage_events')
                ->where('created_at', '>=', now()->subDays(7))
                ->whereIn('outcome', ['succeeded', 'rate_limited', 'provider_error', 'timeout', 'malformed_response'])
                ->selectRaw('COUNT(*) as attempts')
                ->selectRaw('SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) as successes', ['succeeded'])
                ->selectRaw('AVG(duration_ms) as avg_latency_ms')
                ->first();
            $attempts = (int) ($health->attempts ?? 0);
            $successRate = $attempts > 0 ? round(((int) $health->successes / $attempts) * 100, 1) : null;
            $avgLatency = $health?->avg_latency_ms === null ? null : round((float) $health->avg_latency_ms, 1);

            if ($attempts >= $minimumAttempts) {
                if ($successRate !== null && $successRate < $successThreshold) {
                    $alerts[] = [
                        'code' => 'ai_provider_success_rate_low',
                        'severity' => 'warning',
                        'title' => 'AI provider success rate is below threshold',
                        'detail' => $successRate.'% over '.$attempts.' attempts; threshold '.$successThreshold.'%.',
                    ];
                }
                if ($avgLatency !== null && $avgLatency >= $latencyThreshold) {
                    $alerts[] = [
                        'code' => 'ai_provider_latency_high',
                        'severity' => 'warning',
                        'title' => 'AI provider latency is elevated',
                        'detail' => $avgLatency.' ms average over seven days; threshold '.$latencyThreshold.' ms.',
                    ];
                }
            }

            $rateLimits = DB::table('ai_usage_events')
                ->where('created_at', '>=', now()->subDay())
                ->whereIn('outcome', ['rate_limited', 'rate_limited_cooldown'])
                ->count();
            if ($rateLimits >= $rateLimitThreshold) {
                $alerts[] = [
                    'code' => 'ai_rate_limits_high',
                    'severity' => 'warning',
                    'title' => 'AI provider rate limits are elevated',
                    'detail' => $rateLimits.' rate-limited requests in the last 24 hours; threshold '.$rateLimitThreshold.'.',
                ];
            }
        }

        if (Schema::hasTable('jobs')) {
            $reservationExpiredBefore = now()->subSeconds(max(
                1,
                (int) config('queue.connections.'.config('queue.default').'.retry_after', 90),
            ))->timestamp;

            $oldestCreatedAt = DB::table('jobs')
                ->where('available_at', '<=', now()->timestamp)
                ->where(function ($query) use ($reservationExpiredBefore): void {
                    $query->whereNull('reserved_at')
                        ->orWhere('reserved_at', '<=', $reservationExpiredBefore);
                })
                ->min('created_at');
            $oldestAge = is_numeric($oldestCreatedAt)
                ? max(0, (int) floor((now()->timestamp - (int) $oldestCreatedAt) / 60))
                : null;
            if ($oldestAge !== null && $oldestAge >= $queueAgeThreshold) {
                $alerts[] = [
                    'code' => 'queue_backlog_old',
                    'severity' => 'critical',
                    'title' => 'Old queued job backlog detected',
                    'detail' => 'Oldest queued job is '.$oldestAge.' minutes old; threshold '.$queueAgeThreshold.' minutes.',
                ];
            }
        }

        if (Schema::hasTable('failed_jobs')) {
            $failedLast24Hours = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();
            if ($failedLast24Hours >= $failedThreshold) {
                $alerts[] = [
                    'code' => 'failed_jobs_high',
                    'severity' => 'warning',
                    'title' => 'Recent failed jobs exceed threshold',
                    'detail' => $failedLast24Hours.' failed jobs in the last 24 hours; threshold '.$failedThreshold.'.',
                ];
            }
        }

        return $alerts;
    }

    /**
     * Queue active alerts once per recipient and alert code during the cooldown.
     */
    public function dispatchEmails(array $alerts): int
    {
        $recipients = config('services.groq.alerts.emails', []);
        $cooldown = max(1, min(1440, (int) config('services.groq.alerts.email_cooldown_minutes', 30)));
        $queued = 0;

        foreach ($alerts as $alert) {
            foreach ($recipients as $recipient) {
                if (! is_string($recipient) || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
                    continue;
                }

                $key = 'platform-alert-email:'.hash('sha256', strtolower($recipient).'|'.$alert['code']);
                if (! Cache::add($key, true, now()->addMinutes($cooldown))) {
                    continue;
                }

                try {
                    Notification::route('mail', $recipient)->notify(new PlatformOperationalAlertNotification(
                        $alert['code'],
                        $alert['severity'],
                        $alert['title'],
                        $alert['detail'],
                    ));
                    $queued++;
                } catch (\Throwable $exception) {
                    Cache::forget($key);
                    Log::warning('Unable to queue platform operational alert email.', [
                        'alert_code' => $alert['code'],
                        'exception' => get_class($exception),
                    ]);
                }
            }
        }

        return $queued;
    }
}
