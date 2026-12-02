<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommerceOrderSessionItem extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $fillable = ['session_id', 'product_id', 'quantity'];

    protected function casts(): array { return ['quantity' => 'integer']; }

    public function session(): BelongsTo { return $this->belongsTo(CommerceOrderSession::class, 'session_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
