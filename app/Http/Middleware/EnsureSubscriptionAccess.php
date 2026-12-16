<?php

namespace App\Http\Middleware;

use App\Models\TenantSubscription;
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
            ->whereIn('status', ['active', 'past_due', 'cancelled'])
            ->where(function ($query): void {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->exists();

        if ($hasPaidAccess) {
            return $next($request);
        }

        // Billing remains available so customers can view invoices, submit proof,
        // and purchase optional one-time onboarding without an active subscription.
        if ($request->routeIs('business.billing.*')) {
            return $next($request);
        }

        return redirect()
            ->route('business.billing.index')
            ->with('warning', 'Your subscription is not active. Billing access remains available until payment is approved.');
    }
}
