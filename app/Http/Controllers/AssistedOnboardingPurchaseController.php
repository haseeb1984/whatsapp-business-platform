<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\AssistedOnboardingRequest;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\OnboardingPackage;
use App\Models\Tenant;
use App\Models\SubscriptionPlan;
use App\Models\TenantSubscription;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class AssistedOnboardingPurchaseController extends Controller
{
    public function index(): Response
    {
        $tenant = app(TenantContext::class)->tenant();
        $tenantId = $tenant->id;
        $isBillableCustomer = $tenant->isBillableCustomer();
        $invoices = BillingInvoice::query()->where('tenant_id', $tenantId)->get(['id', 'status', 'line_items']);
        $purchasedPackageIds = $invoices
            ->filter(fn (BillingInvoice $invoice) => $invoice->status !== 'voided')
            ->flatMap(fn (BillingInvoice $invoice) => collect($invoice->line_items ?? [])
                ->filter(fn (array $item) => ($item['type'] ?? null) === 'onboarding' && ! empty($item['package_id']))
                ->pluck('package_id'))
            ->unique()->values();

        return Inertia::render('Billing/Index', [
            'invoices' => BillingInvoice::query()->where('tenant_id', $tenantId)->with(['payments' => fn ($q) => $q->select(['id', 'billing_invoice_id', 'status', 'transaction_reference', 'created_at', 'review_note'])->latest()])->latest('issued_at')->get(),
            'methods' => \App\Models\BillingPaymentMethod::query()->where('is_active', true)->where('is_public', true)->orderBy('sort_order')->get(),
            'onboardingPackages' => $isBillableCustomer ? OnboardingPackage::query()->where('is_active', true)->whereNotIn('id', $purchasedPackageIds)->orderBy('sort_order')->get(['id', 'name', 'description', 'price', 'currency', 'features', 'feature_scope', 'feature_entitlements']) : [],
            'purchasedPackageIds' => $purchasedPackageIds,
            'subscriptionPlans' => $isBillableCustomer ? SubscriptionPlan::query()->where('is_active', true)->where('is_public', true)->where('is_contact_sales', false)->orderBy('sort_order')->get(['id', 'name', 'description', 'currency', 'monthly_price', 'yearly_price', 'features', 'feature_entitlements']) : [],
            'currentSubscription' => $isBillableCustomer ? TenantSubscription::query()->where('tenant_id', $tenantId)->whereIn('status', ['pending', 'active', 'past_due'])->with('plan:id,name')->latest()->first() : null,
            'isBillableCustomer' => $isBillableCustomer,
            'productFeatureCatalogue' => config('subscription_features.catalogue', []),
        ]);
    }

    public function cancelSubscription(Request $request): RedirectResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        abort_unless($tenant->isBillableCustomer(), 403, 'The internal workspace is exempt from customer billing.');
        $tenantId = $tenant->id;
        $immediateCancellation = false;
        DB::transaction(function () use ($request, $tenantId, &$immediateCancellation): void {
            $subscription = TenantSubscription::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('status', ['pending', 'active', 'past_due'])
                ->lockForUpdate()
                ->latest()
                ->firstOrFail();
            abort_if($subscription->cancel_at_period_end, 409, 'Cancellation is already scheduled for the end of this billing period.');
            // An active subscription without an end date has no future paid-period boundary
            // to schedule against, so cancellation must take effect immediately.
            $immediateCancellation = $subscription->status === 'pending'
                || $subscription->status === 'past_due'
                || ! $subscription->ends_at
                || $subscription->ends_at->lessThanOrEqualTo(now());

            $subscriptionInvoices = BillingInvoice::query()
                ->where('tenant_id', $tenantId)
                ->where('tenant_subscription_id', $subscription->id)
                ->whereIn('status', ['unpaid', 'overdue'])
                ->lockForUpdate()
                ->get();
            $cancellableInvoices = $subscriptionInvoices->filter(function (BillingInvoice $invoice) use ($subscription): bool {
                $allowedTypes = $subscription->status === 'pending'
                    ? ['subscription', 'subscription_renewal']
                    : ['subscription_renewal'];

                return collect($invoice->line_items ?? [])
                    ->contains(fn (array $item): bool => in_array($item['type'] ?? null, $allowedTypes, true));
            });
            $invoiceIds = $cancellableInvoices->pluck('id')->values();

            abort_if(
                $invoiceIds->isNotEmpty()
                    && BillingPayment::query()->whereIn('billing_invoice_id', $invoiceIds)->where('status', 'pending')->exists(),
                409,
                'A subscription payment proof is awaiting review. Contact Junction Systems before cancelling this subscription.'
            );

            foreach ($cancellableInvoices as $invoice) {
                if ($subscription->status === 'pending') {
                    foreach ($invoice->line_items ?? [] as $lineItem) {
                        if (($lineItem['type'] ?? null) !== 'onboarding' || empty($lineItem['onboarding_request_id'])) {
                            continue;
                        }

                        AssistedOnboardingRequest::query()
                            ->where('tenant_id', $tenantId)
                            ->whereKey($lineItem['onboarding_request_id'])
                            ->where('status', '!=', 'cancelled')
                            ->update(['status' => 'cancelled']);
                    }
                }

                $invoice->update(['status' => 'voided', 'voided_at' => now()]);
            }

            if ($immediateCancellation) {
                $subscription->update([
                    'status' => 'cancelled',
                    'cancelled_at' => now(),
                    'cancel_at_period_end' => false,
                ]);
            } else {
                $subscription->update(['cancel_at_period_end' => true]);
            }

            AuditEvent::query()->create([
                'tenant_id' => $tenantId,
                'actor_user_id' => $request->user()?->getAuthIdentifier(),
                'event' => $immediateCancellation ? 'tenant.subscription.cancelled' : 'tenant.subscription.cancellation_scheduled',
                'subject_type' => 'tenant_subscription',
                'subject_id' => $subscription->id,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                'metadata' => ['ends_at' => $subscription->ends_at?->toIso8601String(), 'billing_cycle' => $subscription->billing_cycle, 'voided_subscription_invoice_ids' => $invoiceIds->all(), 'effective_immediately' => $immediateCancellation],
                'created_at' => now(),
            ]);
        });

        return redirect()->route('business.billing.index')->with(
            'success',
            $immediateCancellation
                ? 'Subscription cancelled. Any unpaid subscription invoice has been voided.'
                : 'Cancellation scheduled. Your access continues until the end of the paid period.'
        );
    }

    public function purchaseSubscription(Request $request): RedirectResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        abort_unless($tenant->isBillableCustomer(), 403, 'The internal workspace is exempt from customer billing.');
        $tenantId = $tenant->id;
        $data = $request->validate([
            'plan_id' => ['required', 'uuid', 'exists:subscription_plans,id'],
            'billing_cycle' => ['required', 'in:monthly,yearly'],
        ]);

        $invoice = DB::transaction(function () use ($request, $tenantId, $data): BillingInvoice {
            Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            $existing = TenantSubscription::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('status', ['pending', 'active', 'past_due'])
                ->lockForUpdate()
                ->first();
            abort_if($existing, 409, 'This workspace already has an active or pending subscription. Contact support to change plans.');

            $plan = SubscriptionPlan::query()
                ->whereKey($data['plan_id'])
                ->where('is_active', true)
                ->where('is_public', true)
                ->where('is_contact_sales', false)
                ->lockForUpdate()
                ->firstOrFail();
            $price = $data['billing_cycle'] === 'yearly' ? $plan->yearly_price : $plan->monthly_price;
            abort_if($price === null, 422, 'The selected plan is not available for this billing cycle.');

            $subscription = TenantSubscription::query()->create([
                'tenant_id' => $tenantId,
                'subscription_plan_id' => $plan->id,
                'billing_cycle' => $data['billing_cycle'],
                'status' => 'pending',
                'currency' => strtoupper($plan->currency),
                'unit_price' => $price,
                'plan_snapshot' => app(\App\Services\Billing\FeatureEntitlement::class)->snapshotForPlan($plan) + ['features' => $plan->features],
            ]);
            $amount = (float) $price;

            $invoice = BillingInvoice::query()->create([
                'tenant_id' => $tenantId,
                'tenant_subscription_id' => $subscription->id,
                'invoice_number' => 'JWA-'.now()->format('Ym').'-'.Str::upper(Str::random(6)),
                'status' => 'unpaid',
                'currency' => strtoupper($plan->currency),
                'subtotal' => $amount,
                'discount_total' => 0,
                'total' => $amount,
                'line_items' => [[
                    'type' => 'subscription',
                    'plan_id' => $plan->id,
                    'plan_name_snapshot' => $plan->name,
                    'description' => $plan->name.' subscription ('.$data['billing_cycle'].')',
                    'billing_cycle' => $data['billing_cycle'],
                    'quantity' => 1,
                    'unit_price' => $amount,
                    'total' => $amount,
                ]],
                'issued_at' => today(),
                'due_at' => today()->addDays(7),
                'notes' => 'Subscription activation is pending manual payment verification.',
            ]);

            AuditEvent::query()->create([
                'tenant_id' => $tenantId,
                'actor_user_id' => $request->user()?->getAuthIdentifier(),
                'event' => 'tenant.subscription.invoice_created',
                'subject_type' => 'billing_invoice',
                'subject_id' => $invoice->id,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                'metadata' => ['subscription_id' => $subscription->id, 'plan_id' => $plan->id, 'billing_cycle' => $data['billing_cycle'], 'amount' => $amount, 'currency' => strtoupper($plan->currency)],
                'created_at' => now(),
            ]);

            return $invoice;
        });

        return redirect()->route('business.billing.index')->with('success', 'Subscription invoice '.$invoice->invoice_number.' created. Submit payment proof; the subscription activates after manual verification.');
    }

    public function purchase(Request $request): RedirectResponse
    {
        $tenant = app(TenantContext::class)->tenant();
        abort_unless($tenant->isBillableCustomer(), 403, 'The internal workspace is exempt from customer billing.');
        $tenantId = $tenant->id;
        $data = $request->validate([
            'package_id' => ['required', 'uuid', 'exists:onboarding_packages,id'],
            'phone' => ['required', 'string', 'max:40'],
            'consent_to_contact' => ['required', 'accepted'],
        ]);

        $invoice = DB::transaction(function () use ($request, $tenantId, $data): BillingInvoice {
            // Serialize package purchases for this workspace before checking for an
            // existing order; otherwise two concurrent requests can both pass the
            // duplicate check and create separate one-time onboarding invoices.
            Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();

            $package = OnboardingPackage::query()->whereKey($data['package_id'])->lockForUpdate()->firstOrFail();
            abort_unless($package->is_active, 404, 'This onboarding package is no longer available.');

            $alreadyOrdered = BillingInvoice::query()
                ->where('tenant_id', $tenantId)
                ->where('status', '!=', 'voided')
                ->whereJsonContains('line_items', ['package_id' => $package->id])
                ->exists();
            abort_if($alreadyOrdered, 409, 'This onboarding package has already been ordered for this workspace.');

            $tenant = Tenant::query()->findOrFail($tenantId);
            $onboardingRequest = AssistedOnboardingRequest::query()->create([
                'tenant_id' => $tenantId,
                'onboarding_package_id' => $package->id,
                'package_name_snapshot' => $package->name,
                'setup_fee_snapshot' => $package->price,
                'currency_snapshot' => strtoupper($package->currency),
                'feature_scope_snapshot' => $package->feature_scope ?? [],
                'feature_entitlements_snapshot' => $package->feature_entitlements ?? [],
                'contact_name' => $request->user()->name,
                'business_name' => $tenant->name,
                'email' => $request->user()->email,
                'phone' => $data['phone'],
                'business_type' => $tenant->business_type,
                'requirements' => 'Created from customer Billing page. Customer requested assisted onboarding.',
                'consent_to_contact' => true,
                'status' => 'requested',
                'payment_status' => 'pending',
            ]);
            $price = (float) $package->price;
            $invoice = BillingInvoice::query()->create([
                'tenant_id' => $tenantId,
                'tenant_subscription_id' => null,
                'invoice_number' => 'JWA-'.now()->format('Ym').'-'.Str::upper(Str::random(6)),
                'status' => 'unpaid',
                'currency' => strtoupper($package->currency),
                'subtotal' => $price,
                'discount_total' => 0,
                'total' => $price,
                'line_items' => [[
                    'type' => 'onboarding',
                    'package_id' => $package->id,
                    'onboarding_request_id' => $onboardingRequest->id,
                    'package_name_snapshot' => $package->name,
                    'feature_scope_snapshot' => $package->feature_scope ?? [],
                    'feature_entitlements_snapshot' => $package->feature_entitlements ?? [],
                    'description' => $package->name.' · Assisted onboarding (one-time)',
                    'quantity' => 1,
                    'unit_price' => $price,
                    'total' => $price,
                ]],
                'issued_at' => today(),
                'due_at' => today()->addDays(7),
                'notes' => 'One-time assisted onboarding purchase. This charge is separate from subscription billing.',
            ]);

            AuditEvent::query()->create([
                'tenant_id' => $tenantId,
                'actor_user_id' => $request->user()?->getAuthIdentifier(),
                'event' => 'tenant.assisted_onboarding.invoice_created',
                'subject_type' => 'billing_invoice',
                'subject_id' => $invoice->id,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                'metadata' => [
                    'package_id' => $package->id,
                    'onboarding_request_id' => $onboardingRequest->id,
                    'package_name' => $package->name,
                    'amount' => $price,
                    'currency' => strtoupper($package->currency),
                ],
                'created_at' => now(),
            ]);

            return $invoice;
        });

        return redirect()->route('business.billing.index')->with('success', 'One-time onboarding invoice '.$invoice->invoice_number.' created. Submit payment proof below; work begins after manual payment verification.');
    }
}
