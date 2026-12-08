<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Concerns\\HasUuids;
use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use Illuminate\\Database\\Eloquent\\Relations\\HasMany;

class BillingInvoice extends Model
{
    use HasUuids;

    protected $fillable = ['tenant_id', 'tenant_subscription_id', 'invoice_number', 'status', 'currency', 'subtotal', 'discount_total', 'total', 'line_items', 'issued_at', 'due_at', 'paid_at', 'voided_at', 'notes'];

    protected function casts(): array
    {
        return ['subtotal' => 'decimal:2', 'discount_total' => 'decimal:2', 'total' => 'decimal:2', 'line_items' => 'array', 'issued_at' => 'date', 'due_at' => 'date', 'paid_at' => 'immutable_datetime', 'voided_at' => 'immutable_datetime'];
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function subscription(): BelongsTo { return $this->belongsTo(TenantSubscription::class, 'tenant_subscription_id'); }
    public function payments(): HasMany { return $this->hasMany(BillingPayment::class); }
}
