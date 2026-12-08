<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Concerns\\HasUuids;
use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;

class BillingPayment extends Model
{
    use HasUuids;

    protected $fillable = ['tenant_id', 'billing_invoice_id', 'billing_payment_method_id', 'submitted_by', 'reviewed_by', 'amount', 'currency', 'transaction_reference', 'receipt_path', 'status', 'customer_note', 'review_note', 'reviewed_at'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'reviewed_at' => 'immutable_datetime'];
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function invoice(): BelongsTo { return $this->belongsTo(BillingInvoice::class, 'billing_invoice_id'); }
    public function method(): BelongsTo { return $this->belongsTo(BillingPaymentMethod::class, 'billing_payment_method_id'); }
    public function submitter(): BelongsTo { return $this->belongsTo(User::class, 'submitted_by'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}
