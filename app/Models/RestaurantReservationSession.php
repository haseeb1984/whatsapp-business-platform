<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RestaurantReservationSession extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = [
        'conversation_id', 'reservation_id', 'state', 'party_size', 'local_date', 'local_time', 'expires_at',
        'last_inbound_message_id', 'last_reply',
    ];

    protected function casts(): array
    {
        return [
            'party_size' => 'integer',
            'local_date' => 'date:Y-m-d',
            'expires_at' => 'immutable_datetime',
            'last_reply' => 'encrypted',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(RestaurantReservation::class);
    }
}
