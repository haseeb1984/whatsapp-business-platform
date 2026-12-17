<?php

namespace App\Services\Billing;

use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\TenantSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeamSeatCapacity
{
    /**
     * Active user memberships and unexpired pending invitations reserve seats.
     * Staff scheduling profiles are deliberately not counted.
     *
     * Call only while the tenant row is locked inside the caller's transaction.
     */
    public function assertCapacity(Tenant $tenant, int $additionalSeats = 0): void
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
        $limit = is_array($limits) && is_numeric($limits['team_members'] ?? null)
            ? max(0, (int) $limits['team_members'])
            : 0;

        if ($limit === 0) {
            return;
        }

        $activeMembers = DB::table('tenant_user')
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->count();

        $pendingInvitations = TenantInvitation::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->count();

        $reserved = $activeMembers + $pendingInvitations + max(0, $additionalSeats);

        if ($reserved > $limit) {
            throw ValidationException::withMessages([
                'email' => "Your subscription allows up to {$limit} team member seat(s), including pending invitations. Remove a member or invitation, or upgrade your plan.",
            ]);
        }
    }
}
