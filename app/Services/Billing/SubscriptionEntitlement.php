<?php

namespace App\\Services\\Billing;

use App\\Models\\Tenant;
use App\\Models\\TenantSubscription;

class SubscriptionEntitlement
{
    /**
     * Check paid access at the point a queued customer operation is executed.
     * The internal workspace is exempt; suspended workspaces are never exempt.
     */
    public function hasPaidAccess(Tenant $tenant): bool
    {
        if ($tenant->status !== 'active') {
            return false;
        }

        if (! $tenant->isBillableCustomer()) {
            return true;
        }

        return TenantSubscription::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['active', 'past_due', 'cancelled'])
            ->where(function ($query): void {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->exists();
    }
}
