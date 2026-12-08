<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Concerns\\HasUuids;
use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\HasMany;

class BillingPaymentMethod extends Model
{
    use HasUuids;

    protected $fillable = ['name', 'type', 'currency', 'account_title', 'account_reference', 'instructions', 'is_active', 'is_public', 'sort_order'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_public' => 'boolean'];
    }

    public function payments(): HasMany { return $this->hasMany(BillingPayment::class); }
}
