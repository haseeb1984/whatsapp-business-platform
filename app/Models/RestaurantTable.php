<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class RestaurantTable extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $table = 'restaurant_tables';

    protected $fillable = ['name', 'capacity', 'active'];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'active' => 'boolean',
        ];
    }
}
