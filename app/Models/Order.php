<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = [
        'customer_id', 'order_number', 'status', 'subtotal_amount', 'shipping_amount',
        'total_amount', 'currency', 'customer_name', 'customer_phone',
        'shipping_address', 'fulfillment_type', 'delivery_zone_name', 'delivery_fee_pending', 'customer_note', 'placed_at', 'fulfilled_at', 'estimated_ready_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal_amount' => 'decimal:2',
            'shipping_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'placed_at' => 'immutable_datetime',
            'shipping_address' => 'encrypted',
            'customer_name' => 'encrypted',
            'customer_phone' => 'encrypted',
            'fulfilled_at' => 'immutable_datetime',
            'estimated_ready_at' => 'immutable_datetime',
            'stock_released_at' => 'immutable_datetime',
            'delivery_fee_pending' => 'boolean',
        ];
    }

    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function items(): HasMany { return $this->hasMany(OrderItem::class); }
    public function statusNotifications(): HasMany { return $this->hasMany(OrderStatusNotification::class); }
}
