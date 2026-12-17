<?php

namespace App\Services\Billing;

use App\Models\Appointment;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class AppointmentQuota
{
    /** Call while the tenant row is locked in the caller's booking transaction. */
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
        $limit = is_array($limits) && is_numeric($limits['appointments_per_month'] ?? null)
            ? max(0, (int) $limits['appointments_per_month'])
            : 0;

        if ($limit === 0) {
            return;
        }

        $timezone = is_string($tenant->timezone) && $tenant->timezone !== '' ? $tenant->timezone : 'UTC';
        $periodStart = CarbonImmutable::now($timezone)->startOfMonth()->utc();
        $periodEnd = $periodStart->setTimezone($timezone)->addMonth()->utc();

        $reserved = Appointment::query()
            ->where('tenant_id', $tenant->id)
            ->where(function ($query): void {
                $query->whereIn('status', ['calendar_pending', 'confirmed'])
                    ->orWhere(fn ($pending) => $pending->where('status', 'pending_hold')->where('hold_expires_at', '>', now()));
            })
            ->where('created_at', '>=', $periodStart)
            ->where('created_at', '<', $periodEnd)
            ->count();

        if ($reserved >= $limit) {
            throw ValidationException::withMessages([
                'appointment' => "Your subscription allows {$limit} appointment booking(s) per calendar month. Upgrade your plan or wait until the next monthly period.",
            ]);
        }
    }
}
