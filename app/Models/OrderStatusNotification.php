<?php

namespace App\\Models;

use App\\Models\\Concerns\\BelongsToTenant;
use Illuminate\\Database\\Eloquent\\Concerns\\HasUuids;
use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;

class OrderStatusNotification extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = ['order_id', 'event', 'status', 'failure_reason'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
