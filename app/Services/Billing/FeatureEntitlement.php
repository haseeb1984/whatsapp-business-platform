<?php

namespace App\Services\Billing;

use App\Models\Tenant;
use App\Models\TenantSubscription;
use Illuminate\Support\Str;

class FeatureEntitlement
{
    public function catalogue(): array
    {
        return config('subscription_features.catalogue', []);
    }

    public function snapshotForPlan(object $plan): array
    {
        $flags = is_array($plan->feature_entitlements ?? null) ? $plan->feature_entitlements : [];

        return [
            'version' => 1,
            'plan_id' => (string) $plan->getKey(),
            'plan_name' => (string) $plan->name,
            'feature_entitlements' => $flags,
            'feature_entitlements_enforced' => $plan->feature_entitlements !== null,
            'limits' => is_array($plan->limits ?? null) ? $plan->limits : [],
            'captured_at' => now()->toIso8601String(),
        ];
    }

    public function allows(Tenant $tenant, string $feature): bool
    {
        if (! $tenant->isBillableCustomer()) {
            return $tenant->status === 'active';
        }

        $subscription = TenantSubscription::query()
            ->where('tenant_id', $tenant->id)
            ->withPaidAccess()
            ->latest('created_at')
            ->first(['plan_snapshot']);

        if (! $subscription) {
            return false;
        }

        $snapshot = $subscription->plan_snapshot ?? [];
        $features = is_array($snapshot['features'] ?? null) ? $snapshot['features'] : [];
        $flags = is_array($snapshot['feature_entitlements'] ?? null) ? $snapshot['feature_entitlements'] : [];

        // New snapshots use the explicit feature map. Older snapshots did not
        // carry one and remain grandfathered until the customer changes plan.
        if (($snapshot['feature_entitlements_enforced'] ?? false) === true) {
            return ($flags[$feature] ?? false) === true;
        }
        if (array_key_exists($feature, $flags)) {
            return $flags[$feature] === true;
        }
        if (array_key_exists($feature, $features) && is_bool($features[$feature])) {
            return $features[$feature];
        }

        return true;
    }

    public function featureForRoute(?string $routeName): ?string
    {
        if (! $routeName) {
            return null;
        }

        foreach (config('subscription_features.route_features', []) as $pattern => $feature) {
            if (Str::is($pattern, $routeName)) {
                return $feature;
            }
        }

        return null;
    }

    public function limit(Tenant $tenant, string $key): ?int
    {
        if (! $tenant->isBillableCustomer()) {
            return null;
        }

        $subscription = TenantSubscription::query()
            ->where('tenant_id', $tenant->id)
            ->withPaidAccess()
            ->latest('created_at')
            ->first(['plan_snapshot']);

        $limits = $subscription?->plan_snapshot['limits'] ?? [];
        $value = is_array($limits) ? ($limits[$key] ?? null) : null;

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
