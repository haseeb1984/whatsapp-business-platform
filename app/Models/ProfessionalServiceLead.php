<?php

namespace App\\Models;

use App\\Models\\Concerns\\BelongsToTenant;
use Illuminate\\Database\\Eloquent\\Concerns\\HasUuids;
use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use Illuminate\\Database\\Eloquent\\Relations\\HasMany;

class ProfessionalServiceLead extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = [
        'customer_id', 'conversation_id', 'assigned_user_id', 'title',
        'service_interest', 'scope_summary', 'budget_currency', 'budget_amount',
        'preferred_timeline', 'qualification_data', 'status', 'qualified_at',
        'converted_at', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'budget_amount' => 'decimal:2',
            'qualification_data' => 'encrypted:array',
            'qualified_at' => 'immutable_datetime',
            'converted_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function proposals(): HasMany
    {
        return $this->hasMany(ProfessionalServiceProposal::class, 'lead_id');
    }
}
