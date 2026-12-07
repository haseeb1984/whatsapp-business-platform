<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = ['order_id', 'product_id', 'product_name', 'sku', 'quantity', 'unit_price', 'line_total', 'inventory_deducted', 'modifiers_snapshot', 'variant_snapshot', 'base_unit_price', 'preparation_minutes_snapshot', 'kitchen_status', 'kitchen_started_at', 'kitchen_ready_at'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'inventory_deducted' => 'boolean', 'unit_price' => 'decimal:2', 'line_total' => 'decimal:2', 'modifiers_snapshot' => 'array', 'variant_snapshot' => 'array', 'base_unit_price' => 'decimal:2', 'preparation_minutes_snapshot' => 'integer', 'kitchen_started_at' => 'immutable_datetime', 'kitchen_ready_at' => 'immutable_datetime'];
    }

    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
