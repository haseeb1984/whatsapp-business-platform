<?php

namespace App\\Http\\Controllers;

use App\\Support\\Tenancy\\TenantContext;
use Illuminate\\Http\\RedirectResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\DB;
use Inertia\\Inertia;
use Inertia\\Response;

class NotificationPreferencesController extends Controller
{
    private const DEFAULTS = [
        'email_conversation_assignments' => true,
        'email_handover_requests' => true,
        'email_order_activity' => true,
    ];

    public function edit(Request $request): Response
    {
        return Inertia::render('Business/Notifications/Index', [
            'preferences' => $this->preferences((int) $request->user()->id),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email_conversation_assignments' => ['required', 'boolean'],
            'email_handover_requests' => ['required', 'boolean'],
            'email_order_activity' => ['required', 'boolean'],
        ]);

        $preferences = [];
        foreach (array_keys(self::DEFAULTS) as $key) {
            $preferences[$key] = filter_var($validated[$key], FILTER_VALIDATE_BOOLEAN);
        }

        DB::table('tenant_user')
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('user_id', $request->user()->id)
            ->where('status', 'active')
            ->update([
                'notification_preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);

        return back()->with('success', 'Notification preferences updated.');
    }

    /** @return array<string, bool> */
    private function preferences(int $userId): array
    {
        $stored = DB::table('tenant_user')
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->value('notification_preferences');

        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }
        if (! is_array($stored)) {
            $stored = [];
        }

        $preferences = [];
        foreach (self::DEFAULTS as $key => $default) {
            $preferences[$key] = (bool) ($stored[$key] ?? $default);
        }

        return $preferences;
    }
}
