<?php

namespace App\Http\Middleware;

use App\Models\TenantSubscription;
use App\Services\Billing\FeatureEntitlement;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSubscriptionAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(TenantContext::class);
        $tenant = $context->tenant();

        // Junction Systems' first-party workspace is not a billable customer.
        if (! $tenant->isBillableCustomer()) {
            return $next($request);
        }

        $hasPaidAccess = TenantSubscription::query()
            ->where('tenant_id', $context->id())
            ->withPaidAccess()
            ->exists();

        if (! $hasPaidAccess) {
            // Billing remains available so customers can view invoices, submit
            // proof, and purchase optional one-time onboarding.
            if ($request->routeIs('business.billing.*')) {
                return $next($request);
            }

            return redirect()
                ->route('business.billing.index')
                ->with('warning', 'Your subscription is not active. Billing access remains available until payment is approved.');
        }

        $entitlements = app(FeatureEntitlement::class);
        foreach ($entitlements->featuresForRoute($request->route()?->getName()) as $feature) {
            if (! $entitlements->allows($tenant, $feature)) {
                abort(403, 'This feature is not included in your current subscription. Upgrade your plan to continue.');
            }
        }

        return $next($request);
    }
}
