<?php

namespace App\\Models;

use Illuminate\\Contracts\\Auth\\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\\Database\\Eloquent\\Factories\\HasFactory;
use Illuminate\\Database\\Eloquent\\Relations\\HasMany;
use Illuminate\\Foundation\\Auth\\User as Authenticatable;
use Illuminate\\Notifications\\Notifiable;

class User extends Authenticatable implements MustVerifyEmailContract
{
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password'];
    protected $hidden = ['password', 'remember_token', 'platform_mfa_secret'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'platform_mfa_secret' => 'encrypted',
            'platform_mfa_enabled_at' => 'datetime',
            'platform_mfa_last_used_counter' => 'integer',
        ];
    }

    public function tenants()
    {
        return $this->belongsToMany(Tenant::class)
            ->withPivot(['role', 'status', 'notification_preferences'])
            ->withTimestamps();
    }

    public function platformMfaRecoveryCodes(): HasMany
    {
        return $this->hasMany(PlatformMfaRecoveryCode::class);
    }
}
