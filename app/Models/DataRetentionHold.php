<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DataRetentionHold extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = [
        'record_type',
        'record_id',
        'reason',
        'placed_by_user_id',
        'expires_at',
        'released_at',
        'released_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'reason' => 'encrypted',
            'expires_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
        ];
    }
}