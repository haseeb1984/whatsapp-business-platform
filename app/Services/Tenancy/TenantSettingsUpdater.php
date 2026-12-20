<?php

namespace App\Services\Tenancy;

use App\Models\Tenant;
use Closure;
use Illuminate\Support\Facades\DB;

class TenantSettingsUpdater
{
    public function update(string $tenantId, Closure $mutator): Tenant
    {
        return DB::transaction(function () use ($tenantId, $mutator): Tenant {
            $tenant = Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            $settings = is_array($tenant->settings) ? $tenant->settings : [];
            $updated = $mutator($settings, $tenant);
            if (! is_array($updated)) {
                throw new \UnexpectedValueException('Tenant settings mutators must return an array.');
            }
            $tenant->forceFill(['settings' => $updated])->save();
            return $tenant->refresh();
        }, 3);
    }
}
