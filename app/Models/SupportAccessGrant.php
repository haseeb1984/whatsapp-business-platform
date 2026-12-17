<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class SupportAccessGrant extends Model {
 use HasUuids;
 protected $fillable=['tenant_id','requested_by_user_id','decided_by_user_id','revoked_by_user_id','purpose','scopes','duration_hours','status','approved_at','expires_at','revoked_at'];
 protected function casts(): array { return ['scopes'=>'array','duration_hours'=>'integer','approved_at'=>'immutable_datetime','expires_at'=>'immutable_datetime','revoked_at'=>'immutable_datetime']; }
 public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
 public function requester(): BelongsTo { return $this->belongsTo(User::class,'requested_by_user_id'); }
 public function decider(): BelongsTo { return $this->belongsTo(User::class,'decided_by_user_id'); }
 public function revoker(): BelongsTo { return $this->belongsTo(User::class,'revoked_by_user_id'); }
 public function isActive(): bool { return $this->status==='approved' && $this->expires_at!==null && $this->expires_at->isFuture() && $this->revoked_at===null; }
}