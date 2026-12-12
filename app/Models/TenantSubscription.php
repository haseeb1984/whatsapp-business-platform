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

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function plan(): BelongsTo { return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id'); }
    public function invoices(): HasMany { return $this->hasMany(BillingInvoice::class); }
}
