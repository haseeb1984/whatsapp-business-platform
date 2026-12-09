<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Models\AssistedOnboardingRequest;
use App\Models\BillingInvoice;
use App\Models\OnboardingPackage;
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
        $tenantId = app(TenantContext::class)->id();
        $invoices = BillingInvoice::query()->where('tenant_id', $tenantId)->get(['id', 'status', 'line_items']);
        $purchasedPackageIds = $invoices
            ->filter(fn (BillingInvoice $invoice) => $invoice->status !== 'voided')
            ->flatMap(fn (BillingInvoice $invoice) => collect($invoice->line_items ?? [])
                ->filter(fn (array $item) => ($item['type'] ?? null) === 'onboarding' && ! empty($item['package_id']))
                ->pluck('package_id'))
            ->unique()->values();

        return Inertia::render('Billing/Index', [
            'invoices' => BillingInvoice::query()->where('tenant_id', $tenantId)->with(['payments' => fn ($q) => $q->latest()])->latest('issued_at')->get(),
            'methods' => \App\Models\BillingPaymentMethod::query()->where('is_active', true)->where('is_public', true)->orderBy('sort_order')->get(),
            'onboardingPackages' => OnboardingPackage::query()->where('is_active', true)->whereNotIn('id', $purchasedPackageIds)->orderBy('sort_order')->get(['id', 'name', 'description', 'price', 'currency', 'features']),
            'purchasedPackageIds' => $purchasedPackageIds,
        ]);
    }

    public function purchase(Request $request): RedirectResponse
    {
        $tenantId = app(TenantContext::class)->id();
        $data = $request->validate([
            'package_id' => ['required', 'uuid', 'exists:onboarding_packages,id'],
            'phone' => ['required', 'string', 'max:40'],
            'consent_to_contact' => ['required', 'accepted'],
        ]);

        $invoice = DB::transaction(function () use ($request, $tenantId, $data): BillingInvoice {
            $package = OnboardingPackage::query()->whereKey($data['package_id'])->lockForUpdate()->firstOrFail();
            abort_unless($package->is_active, 404, 'This onboarding package is no longer available.');

            $alreadyOrdered = BillingInvoice::query()
                ->where('tenant_id', $tenantId)
                ->where('status', '!=', 'voided')
                ->whereJsonContains('line_items', ['package_id' => $package->id])
                ->exists();
            abort_if($alreadyOrdered, 409, 'This onboarding package has already been ordered for this workspace.');

            $onboardingRequest = AssistedOnboardingRequest::query()->create([
                'onboarding_package_id' => $package->id,
                'package_name_snapshot' => $package->name,
                'setup_fee_snapshot' => $package->price,
                'currency_snapshot' => strtoupper($package->currency),
                'contact_name' => $request->user()->name,
                'business_name' => $request->user()->tenants()->whereKey($tenantId)->value('tenants.name') ?? 'Business',
                'email' => $request->user()->email,
                'phone' => $data['phone'],
                'business_type' => $request->user()->tenants()->whereKey($tenantId)->value('tenants.business_type') ?? 'other',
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
