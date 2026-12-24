<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\GoogleCalendarConnection;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\Staff;
use App\Models\WhatsAppConnection;
use App\Services\Billing\FeatureEntitlement;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(): Response
    {
        $context = app(TenantContext::class);
        $tenant = $context->tenant();
        $timezone = $tenant->timezone ?: 'UTC';
        $featureEntitlements = app(FeatureEntitlement::class);
        $featureAccess = collect(array_keys(config('subscription_features.catalogue', [])))
            ->mapWithKeys(fn (string $feature): array => [$feature => $featureEntitlements->allows($tenant, $feature)])
            ->all();
        $hasFeature = fn (string $feature): bool => ($featureAccess[$feature] ?? false) === true;

        $aiUsage = null;
        if ($context->hasAnyRole(['business_admin']) && $hasFeature('ai_assistant') && $hasFeature('business_analytics')) {
            $aiUsageAvailable = Schema::hasTable('ai_usage_events');
            $aiUsageQuery = $aiUsageAvailable
                ? DB::table('ai_usage_events')->where('tenant_id', $context->id())->where('created_at', '>=', now()->subDays(30))
                : null;
            $dailyUsageAvailable = Schema::hasTable('ai_usage_daily');
            $todayUsage = $dailyUsageAvailable
                ? DB::table('ai_usage_daily')->where('tenant_id', $context->id())
                    ->where('usage_date', now($timezone)->toDateString())->first()
                : null;
            $aiUsage = [
                'available' => $aiUsageAvailable,
                'today_available' => $dailyUsageAvailable,
                'today_requests' => (int) ($todayUsage->requests ?? 0),
                'today_tokens' => (int) ($todayUsage->tokens ?? 0),
                'daily_request_limit' => max(0, (int) config('services.groq.daily_request_limit', 0)),
                'attempts_30d' => $aiUsageQuery?->count() ?? 0,
                'tokens_30d' => $aiUsageQuery
                    ? (int) (clone $aiUsageQuery)->selectRaw('COALESCE(SUM(COALESCE(prompt_tokens, 0) + COALESCE(completion_tokens, 0)), 0) as total')->value('total')
                    : 0,
                'failures_24h' => $aiUsageAvailable
                    ? DB::table('ai_usage_events')->where('tenant_id', $context->id())
                        ->where('created_at', '>=', now()->subDay())->whereNotIn('outcome', ['succeeded'])->count()
                    : 0,
            ];
        }

        $upcomingAppointments = $hasFeature('appointments')
            ? Appointment::query()
                ->with(['customer', 'staff'])
                ->where('status', 'confirmed')
                ->where('calendar_sync_status', 'synced')
                ->where('starts_at', '>=', now())
                ->orderBy('starts_at')
                ->limit(6)
                ->get()
                ->map(fn (Appointment $appointment): array => [
                    'id' => $appointment->id,
                    'customer' => $appointment->customer?->display_name ?: $appointment->customer?->whatsapp_wa_id,
                    'service' => $appointment->service_name,
                    'staff' => $appointment->staff?->name,
                    'starts_at' => $appointment->starts_at?->setTimezone($timezone)->toIso8601String(),
                    'starts_at_label' => $appointment->starts_at?->setTimezone($timezone)->format('D, d M · H:i'),
                ])->all()
            : [];

        $recentConversations = $hasFeature('shared_inbox')
            ? Conversation::query()
                ->with(['customer', 'latestMessage'])
                ->where('status', 'open')
                ->orderByDesc('last_message_at')
                ->limit(6)
                ->get()
                ->map(fn (Conversation $conversation): array => [
                    'id' => $conversation->id,
                    'customer' => $conversation->customer?->display_name ?: $conversation->customer?->whatsapp_wa_id,
                    'automation_state' => $conversation->automation_state,
                    'last_message' => $conversation->latestMessage?->body
                        ? Str::limit($conversation->latestMessage->body, 100)
                        : 'No message content',
                    'last_message_at' => $conversation->last_message_at?->setTimezone($timezone)->format('D, H:i'),
                ])->all()
            : [];

        $hasAppointments = $hasFeature('appointments');

        return Inertia::render('Dashboard', [
            'tenant' => ['id' => $tenant->id, 'name' => $tenant->name, 'timezone' => $timezone, 'business_type' => $tenant->business_type],
            'feature_access' => $featureAccess,
            'current_user_role' => $context->role(),
            'ai_usage' => $aiUsage,
            'metrics' => [
                 'customers' => $hasFeature('business_analytics') && $hasFeature('shared_inbox') ? Customer::query()->count() : 0,
                 'open_conversations' => $hasFeature('business_analytics') && $hasFeature('shared_inbox') ? Conversation::query()->where('status', 'open')->count() : 0,
                 'waiting_for_staff' => $hasFeature('business_analytics') && $hasFeature('shared_inbox') && $hasFeature('team_collaboration')
                    ? Conversation::query()->where('status', 'open')->where('automation_state', 'WAITING_FOR_STAFF')->count()
                    : 0,
                 'upcoming_appointments' => $hasFeature('business_analytics') && $hasAppointments
                    ? Appointment::query()->where('status', 'confirmed')->where('calendar_sync_status', 'synced')->where('starts_at', '>=', now())->count()
                    : 0,
                 'calendar_attention' => $hasFeature('business_analytics') && $hasAppointments && $hasFeature('google_calendar')
                    ? Appointment::query()->whereIn('status', ['calendar_pending', 'confirmed'])->whereIn('calendar_sync_status', ['pending', 'unknown', 'failed'])->count()
                    : 0,
                 'active_services' => $hasFeature('business_analytics') && $hasFeature('services') ? Service::query()->where('active', true)->count() : 0,
                 'active_products' => $hasFeature('business_analytics') && $hasFeature('commerce') ? Product::query()->where('active', true)->count() : 0,
                 'orders' => $hasFeature('business_analytics') && $hasFeature('commerce') ? Order::query()->count() : 0,
                 'active_staff' => $hasFeature('business_analytics') && $hasFeature('staff_scheduling') ? Staff::query()->where('active', true)->count() : 0,
                 'pending_reminders' => $hasFeature('business_analytics') && $hasAppointments
                    ? AppointmentReminder::query()->whereIn('status', ['pending', 'queued', 'processing', 'blocked_template_required'])->where('scheduled_at', '>=', now())->count()
                    : 0,
            ],
            'integrations' => [
                'whatsapp' => $hasFeature('whatsapp') && WhatsAppConnection::query()->where('status', 'active')->exists(),
                'google_calendar' => $hasFeature('google_calendar') && GoogleCalendarConnection::query()->where('status', 'connected')->exists(),
            ],
            'recent_conversations' => $recentConversations,
            'upcoming_appointments' => $upcomingAppointments,
        ]);
    }
}
