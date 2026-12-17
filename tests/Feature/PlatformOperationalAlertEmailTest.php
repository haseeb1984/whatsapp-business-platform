<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\PlatformOperationalAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformOperationalAlertEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_platform_alerts_are_emailed_once_per_recipient_during_the_cooldown(): void
    {
        config([
            'platform.admin_emails' => ['platform-admin@example.test'],
            'services.groq.alerts.emails' => ['ops@example.test'],
            'services.groq.alerts.email_cooldown_minutes' => 30,
            'services.groq.alerts.failed_jobs_24h' => 5,
        ]);
        Cache::flush();
        Notification::fake();

        $admin = $this->user('platform-admin@example.test');

        for ($i = 0; $i < 5; $i++) {
            DB::table('failed_jobs')->insert([
                'uuid' => (string) Str::uuid(),
                'connection' => 'database',
                'queue' => 'default',
                'payload' => '{}',
                'exception' => 'Test failure',
                'failed_at' => now()->subMinutes($i),
            ]);
        }

        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->get('/platform')->assertOk();
        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->get('/platform')->assertOk();

        Notification::assertSentOnDemand(
            PlatformOperationalAlertNotification::class,
            fn ($notification, $channels, $notifiable): bool =>
                $notifiable->routes['mail'] === 'ops@example.test'
                && $notification->code === 'failed_jobs_high'
        );
        Notification::assertSentOnDemandTimes(PlatformOperationalAlertNotification::class, 1);
    }

    public function test_platform_alert_emails_are_not_dispatched_when_no_recipients_are_configured(): void
    {
        config([
            'platform.admin_emails' => ['platform-admin@example.test'],
            'services.groq.alerts.emails' => [],
            'services.groq.alerts.failed_jobs_24h' => 1,
        ]);
        Notification::fake();

        $admin = $this->user('platform-admin@example.test');

        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'Test failure',
            'failed_at' => now(),
        ]);

        $this->actingAs($admin)->withSession(['platform_mfa_verified_user_id' => (string) $admin->id])->get('/platform')->assertOk();

        Notification::assertNothingSent();
    }


    public function test_scheduled_alert_command_queues_alerts_without_a_dashboard_visit(): void
    {
        config([
            'services.groq.alerts.emails' => ['ops@example.test'],
            'services.groq.alerts.email_cooldown_minutes' => 30,
            'services.groq.alerts.failed_jobs_24h' => 2,
        ]);
        Cache::flush();
        Notification::fake();

        foreach (range(1, 2) as $index) {
            DB::table('failed_jobs')->insert([
                'uuid' => (string) Str::uuid(),
                'connection' => 'database',
                'queue' => 'default',
                'payload' => '{}',
                'exception' => 'Test failure',
                'failed_at' => now()->subMinutes($index),
            ]);
        }

        Artisan::call('platform:send-operational-alerts');

        Notification::assertSentOnDemand(
            PlatformOperationalAlertNotification::class,
            fn ($notification, $channels, $notifiable): bool =>
                $notifiable->routes['mail'] === 'ops@example.test'
                && $notification->code === 'failed_jobs_high'
        );
        Notification::assertSentOnDemandTimes(PlatformOperationalAlertNotification::class, 1);
    }


    public function test_queue_alert_includes_expired_reservations_but_ignores_active_worker_leases(): void
    {
        config([
            'services.groq.alerts.emails' => ['ops@example.test'],
            'services.groq.alerts.queue_oldest_age_minutes' => 10,
            'queue.default' => 'database',
            'queue.connections.database.retry_after' => 90,
        ]);
        Cache::flush();
        Notification::fake();

        DB::table('jobs')->insert([
            [
                'queue' => 'default',
                'payload' => '{}',
                'attempts' => 1,
                'reserved_at' => now()->subMinutes(5)->timestamp,
                'available_at' => now()->subMinutes(20)->timestamp,
                'created_at' => now()->subMinutes(20)->timestamp,
            ],
            [
                'queue' => 'default',
                'payload' => '{}',
                'attempts' => 1,
                'reserved_at' => now()->subSeconds(30)->timestamp,
                'available_at' => now()->subMinutes(20)->timestamp,
                'created_at' => now()->subMinutes(25)->timestamp,
            ],
        ]);

        Artisan::call('platform:send-operational-alerts');

        Notification::assertSentOnDemand(
            PlatformOperationalAlertNotification::class,
            fn ($notification): bool => $notification->code === 'queue_backlog_old'
        );
        Notification::assertSentOnDemandTimes(PlatformOperationalAlertNotification::class, 1);
    }

    private function user(string $email): User
    {
        $user = User::query()->create([
            'name' => 'Platform User',
            'email' => $email,
            'password' => 'StrongPassword123',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        if (in_array(mb_strtolower($email), config('platform.admin_emails', []), true)) {
            $user->forceFill([
                'platform_mfa_secret' => app(\App\Support\Security\Totp::class)->generateSecret(),
                'platform_mfa_enabled_at' => now(),
            ])->save();
        }

        return $user;
    }
}
