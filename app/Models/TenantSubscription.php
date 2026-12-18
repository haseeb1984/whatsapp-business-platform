<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TenantSubscription extends Model
{
    use HasUuids;

    protected $fillable = ['tenant_id', 'subscription_plan_id', 'billing_cycle', 'status', 'currency', 'unit_price', 'starts_at', 'ends_at', 'next_billing_at', 'cancelled_at', 'cancel_at_period_end', 'plan_snapshot'];

    protected function casts(): array
    {
        return ['unit_price' => 'decimal:2', 'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'next_billing_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime', 'cancel_at_period_end' => 'boolean', 'plan_snapshot' => 'array'];
    }



    /**
     * Resolve paid access consistently across requests, jobs and quota checks.
     * Cancelled subscriptions require an explicit future paid-through date.
     */
    public function scopeWithPaidAccess(\Illuminate\Database\Eloquent\Builder $query, ?\Carbon\CarbonInterface $at = null): \Illuminate\Database\Eloquent\Builder
    {
        $at ??= now();

        return $query->where(function (\Illuminate\Database\Eloquent\Builder $paid) use ($at): void {
            $paid->where(function (\Illuminate\Database\Eloquent\Builder $active) use ($at): void {
                $active->where('status', 'active')
                    ->where(function ($starts) use ($at): void {
                        $starts->whereNull('starts_at')->orWhere('starts_at', '<=', $at);
                    })
                    ->where(function ($ends) use ($at): void {
                        $ends->whereNull('ends_at')->orWhere('ends_at', '>', $at);
                    });
            })->orWhere(function (\Illuminate\Database\Eloquent\Builder $pastDue) use ($at): void {
                $pastDue->where('status', 'past_due')
                    ->whereNotNull('ends_at')
                    ->where('ends_at', '>', $at)
                    ->where(function ($starts) use ($at): void {
                        $starts->whereNull('starts_at')->orWhere('starts_at', '<=', $at);
                    });
            })->orWhere(function (\Illuminate\Database\Eloquent\Builder $cancelled) use ($at): void {
                $cancelled->where('status', 'cancelled')
                    ->whereNotNull('ends_at')
                    ->where('ends_at', '>', $at)
                    ->where(function ($starts) use ($at): void {
                        $starts->whereNull('starts_at')->orWhere('starts_at', '<=', $at);
                    });
            });
        });
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function plan(): BelongsTo { return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id'); }
    public function invoices(): HasMany { return $this->hasMany(BillingInvoice::class); }
}
