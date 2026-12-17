<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = [
        'sku', 'name', 'category', 'description', 'price_amount', 'currency',
        'track_inventory', 'stock_quantity', 'low_stock_threshold', 'active', 'modifiers', 'allergen_notes', 'variants', 'preparation_minutes',
    ];

    public function inventoryMovements(): HasMany\n    {\n        return $this->hasMany(InventoryMovement::class)->latest();\n    }\n\n    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class)->latest();
    }

    protected function casts(): array
    {
        return [
            'price_amount' => 'decimal:2',
            'track_inventory' => 'boolean',
            'stock_quantity' => 'integer',
            'low_stock_threshold' => 'integer',
            'preparation_minutes' => 'integer',
            'active' => 'boolean',
            'modifiers' => 'array',
            'variants' => 'array',
        ];
    }
}
