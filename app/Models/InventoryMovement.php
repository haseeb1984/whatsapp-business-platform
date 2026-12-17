<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryMovement extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = [
        'product_id', 'order_id', 'order_item_id', 'actor_user_id',
        'movement_type', 'variant_id', 'quantity_delta',
        'stock_before', 'stock_after', 'reason',
    ];

    public function actor(): BelongsTo
     {\n        return $this->belongsTo(User::class, 'actor_user_id');\n    }\n\n    protected function casts(): array
    {
        return [
            'quantity_delta' => 'integer',
            'stock_before' => 'integer',
            'stock_after' => 'integer',
        ];
    }
}
