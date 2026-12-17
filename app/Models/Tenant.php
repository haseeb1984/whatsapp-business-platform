<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
class Tenant extends Model
{
    use HasUuids;
    protected $fillable = ['name','business_type','slug','status','timezone','locale','settings'];
    protected $hidden = ['settings'];
    protected function casts(): array { return ['settings' => 'array', 'is_internal' => 'boolean']; }
    protected static function booted(): void
    {
        static::updating(function (Tenant $tenant): void {
            if (! (bool) $tenant->getOriginal('is_internal')) {
                return;
            }

            if ($tenant->isDirty('status') && $tenant->status !== 'active') {
                abort(409, 'The Junction Systems internal workspace cannot be suspended through ordinary tenant lifecycle actions.');
            }

            if ($tenant->isDirty('is_internal') && ! $tenant->is_internal) {
                abort(409, 'The first-party workspace marker cannot be removed.');
            }

            if ($tenant->isDirty('internal_key') && $tenant->internal_key !== 'junction-systems') {
                abort(409, 'The first-party workspace key is protected.');
            }
        });

        static::deleting(function (Tenant $tenant): void {
            if ($tenant->is_internal) {
                abort(409, 'The Junction Systems internal workspace is protected from deletion.');
            }
        });
    }

    public function isBillableCustomer(): bool
    {
        return ! $this->is_internal;
    }

    public function users(): BelongsToMany {
        return $this->belongsToMany(User::class)->withPivot(['role','status','notification_preferences'])->withTimestamps();
    }
}
