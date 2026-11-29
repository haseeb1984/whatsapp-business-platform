<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Gate;
class Tenant extends Model
{
    use HasUuids;
    protected $fillable = ['name','slug','status','timezone','locale','settings'];
    protected function casts(): array { return ['settings' => 'array', 'is_internal' => 'boolean']; }
    protected static function booted(): void
    {
        static::deleting(function (Tenant $tenant): void {
            if ($tenant->is_internal) {
                abort(409, 'The Junction Systems internal workspace is protected from deletion.');
            }
        });
    }

    public function users(): BelongsToMany {
        return $this->belongsToMany(User::class)->withPivot(['role','status','notification_preferences'])->withTimestamps();
    }
}
