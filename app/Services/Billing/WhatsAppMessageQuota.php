<?php

namespace App\Services\Billing;

use App\Models\Message;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use Carbon\CarbonImmutable;

class WhatsAppMessageQuota
{
    /**
     * Call while the tenant row is locked in the caller's transaction.
     * Pending/sending/unknown provider requests reserve capacity; rejected
     * messages release it. Inbound messages and internal workspaces are free.
     */
    public function assertCapacity(Tenant $tenant): void
    {
        if (! $tenant->isBillableCustomer()) {
            return;
        }

        $subscription = TenantSubscription::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['active', 'past_due', 'cancelled'])
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->latest('created_at')
            ->first(['plan_snapshot']);

        $limits = $subscription?->plan_snapshot['limits'] ?? [];
        $limit = is_array($limits) && is_numeric($limits['whatsapp_messages_per_month'] ?? null)
            ? max(0, (int) $limits['whatsapp_messages_per_month'])
            : 0;

        if ($limit === 0) {
            return;
        }

        $timezone = is_string($tenant->timezone) && $tenant->timezone !== '' ? $tenant->timezone : 'UTC';
        $periodStartLocal = CarbonImmutable::now($timezone)->startOfMonth();
        $periodEndLocal = $periodStartLocal->addMonth();
        $periodStart = $periodStartLocal->utc();
        $periodEnd = $periodEndLocal->utc();

        $reserved = Message::query()
            ->where('tenant_id', $tenant->id)
            ->where('direction', 'outbound')
            ->whereIn('delivery_status', ['pending', 'sending', 'sent', 'delivered', 'read', 'unknown'])
            ->where('created_at', '>=', $periodStart)
            ->where('created_at', '<', $periodEnd)
            ->count();

        if ($reserved >= $limit) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'message' => "Your subscription allows {$limit} outbound WhatsApp message(s) per calendar month. Upgrade your plan or wait until the next monthly period.",
            ]);
        }
    }
}
