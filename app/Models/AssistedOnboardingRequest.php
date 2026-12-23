<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AssistedOnboardingRequest extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id', 'onboarding_package_id', 'package_name_snapshot', 'setup_fee_snapshot', 'currency_snapshot',
        'feature_scope_snapshot', 'feature_entitlements_snapshot',
        'contact_name', 'business_name', 'email', 'phone', 'business_type', 'requirements',
        'consent_to_contact', 'status', 'payment_status', 'internal_notes', 'scheduled_at', 'completed_at',
    ];

    public function tenant(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Tenant::class); }

    protected function casts(): array
    {
        return [
            'setup_fee_snapshot' => 'decimal:2',
            'feature_scope_snapshot' => 'array',
            'feature_entitlements_snapshot' => 'array',
            'consent_to_contact' => 'boolean',
            'scheduled_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
