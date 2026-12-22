<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RestaurantReservation extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = [
        'customer_id', 'restaurant_table_id', 'party_size', 'starts_at', 'ends_at',
        'status', 'source', 'idempotency_key', 'customer_note', 'confirmed_at', 'cancelled_at', 'hold_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'party_size' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'hold_expires_at' => 'immutable_datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function restaurantTable(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(RestaurantReservationNotification::class);
    }
}
