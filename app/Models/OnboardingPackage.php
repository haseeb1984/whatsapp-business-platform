<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class OnboardingPackage extends Model
{
    use HasUuids;

    protected $fillable = ['name', 'slug', 'description', 'price', 'currency', 'features', 'feature_scope', 'feature_entitlements', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'features' => 'array', 'feature_scope' => 'array', 'feature_entitlements' => 'array', 'is_active' => 'boolean'];
    }
}
