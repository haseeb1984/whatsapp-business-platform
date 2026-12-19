<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CustomerDeletionRequest extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = [
        'customer_id',
        'customer_identifier_hash',
        'requested_by_user_id',
        'reason',
        'status',
        'requested_at',
        'scheduled_for',
        'advance_notified_at',
        'hold_notified_at',
        'completed_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'reason' => 'encrypted',
            'requested_at' => 'immutable_datetime',
            'scheduled_for' => 'immutable_datetime',
            'advance_notified_at' => 'immutable_datetime',
            'hold_notified_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}