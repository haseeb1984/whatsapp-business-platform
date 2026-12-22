<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommerceOrderSession extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = [
        'conversation_id', 'state', 'product_id', 'variant_id', 'quantity', 'shipping_address', 'fulfillment_type',
        'order_id', 'shipping_fee_snapshot', 'delivery_zone_name', 'delivery_fee_pending', 'last_inbound_message_id', 'last_reply', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'shipping_address' => 'encrypted',
            'last_reply' => 'encrypted',
            'quantity' => 'integer',
            'shipping_fee_snapshot' => 'decimal:2',
            'delivery_fee_pending' => 'boolean',
            'expires_at' => 'immutable_datetime',
        ];
    }

    public function conversation(): BelongsTo { return $this->belongsTo(Conversation::class); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
}
