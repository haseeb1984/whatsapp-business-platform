<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model
{
    use HasUuids;

    protected $fillable = ['name', 'slug', 'description', 'currency', 'monthly_price', 'yearly_price', 'features', 'feature_entitlements', 'limits', 'is_active', 'is_public', 'is_contact_sales', 'sort_order'];

    protected function casts(): array
    {
        return ['monthly_price' => 'decimal:2', 'yearly_price' => 'decimal:2', 'features' => 'array', 'feature_entitlements' => 'array', 'limits' => 'array', 'is_active' => 'boolean', 'is_public' => 'boolean', 'is_contact_sales' => 'boolean'];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(TenantSubscription::class);
    }
}
