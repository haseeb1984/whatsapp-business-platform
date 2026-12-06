<?php

namespace App\\Models;

use App\\Models\\Concerns\\BelongsToTenant;
use Illuminate\\Database\\Eloquent\\Concerns\\HasUuids;
use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;

class RestaurantReservationNotification extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = [
        'restaurant_reservation_id', 'event', 'status', 'message_id', 'failure_reason',
    ];

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(RestaurantReservation::class, 'restaurant_reservation_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
