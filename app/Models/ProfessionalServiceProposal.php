<?php

namespace App\\Models;

use App\\Models\\Concerns\\BelongsToTenant;
use Illuminate\\Database\\Eloquent\\Concerns\\HasUuids;
use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;

class ProfessionalServiceProposal extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = [
        'lead_id', 'revision', 'created_by_user_id', 'approved_by_user_id',
        'title', 'scope_summary', 'line_items', 'subtotal_amount', 'tax_amount',
        'total_amount', 'currency', 'status', 'valid_until', 'approved_at',
        'sent_at', 'accepted_at', 'declined_at', 'withdrawn_at',
    ];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'line_items' => 'encrypted:array',
            'subtotal_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'valid_until' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'declined_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(ProfessionalServiceLead::class, 'lead_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }
}
