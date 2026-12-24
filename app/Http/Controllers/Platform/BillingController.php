<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AssistedOnboardingRequest;
use App\Models\AuditEvent;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\BillingPaymentMethod;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\SubscriptionPlan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BillingController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Platform/Billing', [
            'tenants' => Tenant::query()->where('is_internal', false)->orderBy('name')->get(['id', 'name']),
            'plans' => SubscriptionPlan::query()->where('is_active', true)->orderBy('sort_order')->get(['id', 'name', 'currency', 'monthly_price', 'yearly_price']),
            'methods' => BillingPaymentMethod::query()->orderBy('sort_order')->get(),
            'invoices' => BillingInvoice::query()->with('tenant:id,name')->latest()->limit(100)->get(),
            'payments' => BillingPayment::query()->with(['tenant:id,name', 'invoice:id,invoice_number,total,currency'])->latest()->limit(100)->get(),
        ]);
    }

    public function createInvoice(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'tenant_id' => ['required', 'uuid', 'exists:tenants,id'],
            'plan_id' => ['nullable', 'uuid', 'exists:subscription_plans,id'],
            'billing_cycle' => ['nullable', 'in:monthly,yearly'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'due_at' => ['nullable', 'date', 'after_or_equal:today'],
            'onboarding_fee' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'onboarding_description' => ['nullable', 'string', 'max:180'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $tenant = Tenant::query()->whereKey($data['tenant_id'])->where('is_internal', false)->firstOrFail();
        $currency = strtoupper($data['currency']);
        $invoice = DB::transaction(function () use ($data, $tenant, $currency): BillingInvoice {
            $items = [];
            $subscription = null;

            if (!empty($data['plan_id'])) {
                Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
                abort_if(
                    TenantSubscription::query()->where('tenant_id', $tenant->id)->whereIn('status', ['pending', 'active', 'past_due'])->exists(),
                    409,
                    'This tenant already has a pending or current subscription. Resolve it before issuing another subscription invoice.'
                );

                $plan = SubscriptionPlan::query()->whereKey($data['plan_id'])->where('is_active', true)->firstOrFail();
                $cycle = $data['billing_cycle'] ?? 'monthly';
                $price = $cycle === 'yearly' ? $plan->yearly_price : $plan->monthly_price;
                abort_if($price === null, 422, 'The selected plan does not have a price for this billing cycle.');
                abort_unless($plan->currency === $currency, 422, 'Invoice currency must match the selected plan currency.');

                $items[] = ['type' => 'subscription', 'description' => $plan->name.' subscription ('.$cycle.')', 'quantity' => 1, 'unit_price' => (float) $price, 'total' => (float) $price];
                $subscription = TenantSubscription::query()->create([
                    'tenant_id' => $tenant->id,
                    'subscription_plan_id' => $plan->id,
                    'billing_cycle' => $cycle,
                    'status' => 'pending',
                    'currency' => $plan->currency,
                    'unit_price' => $price,
                    'plan_snapshot' => app(\\App\\Services\\Billing\\FeatureEntitlement::class)->snapshotForPlan($plan) + ['features' => $plan->features],
                ]);
            }

            if (($data['onboarding_fee'] ?? 0) > 0) {
                $fee = (float) $data['onboarding_fee'];
                $items[] = ['type' => 'onboarding', 'description' => ($data['onboarding_description'] ?? null) ?: 'Assisted onboarding · one-time', 'quantity' => 1, 'unit_price' => $fee, 'total' => $fee];
            }

            abort_if(count($items) === 0, 422, 'Add a subscription plan or a one-time onboarding fee.');
            $subtotal = array_sum(array_column($items, 'total'));

            return BillingInvoice::query()->create([
                'tenant_id' => $tenant->id,
                'tenant_subscription_id' => $subscription?->id,
                'invoice_number' => 'JWA-'.now()->format('Ym').'-'.Str::upper(Str::random(6)),
                'status' => 'unpaid',
                'currency' => $currency,
                'subtotal' => $subtotal,
                'discount_total' => 0,
                'total' => $subtotal,
                'line_items' => $items,
                'issued_at' => today(),
                'due_at' => $data['due_at'] ?? today()->addDays(7),
                'notes' => $data['notes'] ?? null,
            ]);
        });

        $this->audit($request, 'billing.invoice.created', $invoice, ['tenant_id' => $tenant->id, 'total' => $invoice->total, 'line_items' => $invoice->line_items]);
        return back()->with('success', 'Invoice '.$invoice->invoice_number.' created.');
    }

    public function storeMethod(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'type' => ['required', 'in:bank_transfer,easypaisa,jazzcash,payoneer,other'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'account_title' => ['nullable', 'string', 'max:160'],
            'account_reference' => ['nullable', 'string', 'max:180'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
            'is_public' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:10000'],
        ]);
        $method = BillingPaymentMethod::query()->create([...$data, 'currency' => strtoupper($data['currency'])]);
        $this->audit($request, 'billing.payment_method.created', $method, ['name' => $method->name, 'type' => $method->type]);
        return back()->with('success', 'Payment method saved.');
    }

    public function updateMethod(Request $request, BillingPaymentMethod $method): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'type' => ['required', 'in:bank_transfer,easypaisa,jazzcash,payoneer,other'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'account_title' => ['nullable', 'string', 'max:160'],
            'account_reference' => ['nullable', 'string', 'max:180'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
            'is_public' => ['required', 'boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:10000'],
        ]);
        $method->update([...$data, 'currency' => strtoupper($data['currency'])]);
        $this->audit($request, 'billing.payment_method.updated', $method, ['name' => $method->name]);
        return back()->with('success', 'Payment method updated.');
    }

    public function reviewPayment(Request $request, BillingPayment $payment): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'review_note' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $payment, $data): void {
            $locked = BillingPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'pending', 409, 'This payment has already been reviewed.');

            // Match the subscription -> invoice lock order used by the renewal
            // scheduler so simultaneous approval and renewal reconciliation cannot
            // deadlock by acquiring these two rows in opposite order.
            $invoiceReference = BillingInvoice::query()
                ->where('tenant_id', $locked->tenant_id)
                ->whereKey($locked->billing_invoice_id)
                ->firstOrFail();
            $subscription = $invoiceReference->tenant_subscription_id
                ? TenantSubscription::query()
                    ->where('tenant_id', $invoiceReference->tenant_id)
                    ->whereKey($invoiceReference->tenant_subscription_id)
                    ->lockForUpdate()
                    ->firstOrFail()
                : null;
            $invoice = BillingInvoice::query()
                ->where('tenant_id', $locked->tenant_id)
                ->whereKey($locked->billing_invoice_id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless((string) $locked->tenant_id === (string) $invoice->tenant_id, 409, 'Payment and invoice tenant mismatch.');
            abort_unless(
                ! $subscription || (string) $subscription->tenant_id === (string) $invoice->tenant_id,
                409,
                'Subscription and invoice tenant mismatch.'
            );

            if ($data['decision'] === 'approve') {
                abort_unless(in_array($invoice->status, ['unpaid', 'overdue'], true), 409, 'This invoice is no longer payable.');
                abort_unless(strtoupper($locked->currency) === strtoupper($invoice->currency), 422, 'Payment currency does not match invoice currency.');
                abort_unless(number_format((float) $locked->amount, 2, '.', '') === number_format((float) $invoice->total, 2, '.', ''), 422, 'Payment amount must exactly match the invoice total. Partial payments are not supported.');
                $invoice->update(['status' => 'paid', 'paid_at' => now()]);

                foreach ($invoice->line_items ?? [] as $lineItem) {
                    if (($lineItem['type'] ?? null) !== 'onboarding' || empty($lineItem['onboarding_request_id'])) {
                        continue;
                    }

                    $onboardingRequest = AssistedOnboardingRequest::query()
                        ->where('tenant_id', $invoice->tenant_id)
                        ->whereKey($lineItem['onboarding_request_id'])
                        ->lockForUpdate()
                        ->firstOrFail();
                    abort_unless($onboardingRequest->status !== 'cancelled', 409, 'Cancelled onboarding requests cannot be paid.');

                    $onboardingRequest->update([
                        'payment_status' => 'paid',
                        'status' => $onboardingRequest->status === 'requested' ? 'reviewing' : $onboardingRequest->status,
                    ]);
                }

                if ($invoice->tenant_subscription_id) {
                    abort_unless($subscription, 409, 'The invoice subscription could not be loaded.');
                    $isRenewal = collect($invoice->line_items ?? [])->contains(fn (array $item): bool => ($item['type'] ?? null) === 'subscription_renewal');
                    if ($isRenewal) {
                        abort_unless(in_array($subscription->status, ['past_due', 'active'], true), 409, 'This subscription cannot be renewed from its current status.');

                        $continuesPaidPeriod = $subscription->ends_at && $subscription->ends_at->isFuture();
                        $start = $continuesPaidPeriod ? $subscription->ends_at->copy() : now();
                        $snapshot = $subscription->plan_snapshot ?? [];

                        // Preserve the original billing anniversary across short months
                        // and delayed manual renewals. Legacy subscriptions fall back to
                        // their original activation date, not the renewal payment date.
                        if (empty($snapshot['billing_anchor_day'])) {
                            $anchor = $subscription->starts_at ?? $start;
                            $snapshot['billing_anchor_day'] = (int) $anchor->day;
                            $snapshot['billing_anchor_month'] = (int) $anchor->month;
                        }

                        $end = $this->nextBillingPeriodEnd($start, $subscription->billing_cycle, $snapshot);
                        $subscription->update([
                            'status' => 'active',
                            'starts_at' => $subscription->starts_at ?? $start,
                            'ends_at' => $end,
                            'next_billing_at' => $end,
                            'plan_snapshot' => $snapshot,
                        ]);
                    } else {
                        abort_unless($subscription->status === 'pending', 409, 'This initial subscription invoice has already been processed.');
                        $start = now();
                        $snapshot = $subscription->plan_snapshot ?? [];
                        $snapshot['billing_anchor_day'] = (int) $start->day;
                        $snapshot['billing_anchor_month'] = (int) $start->month;
                        $end = $this->nextBillingPeriodEnd($start, $subscription->billing_cycle, $snapshot);
                        $subscription->update([
                            'status' => 'active',
                            'starts_at' => $start,
                            'ends_at' => $end,
                            'next_billing_at' => $end,
                            'plan_snapshot' => $snapshot,
                        ]);
                    }
                }
            }

            $locked->update([
                'status' => $data['decision'] === 'approve' ? 'approved' : 'rejected',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'review_note' => $data['review_note'] ?? null,
            ]);
            $this->audit($request, 'billing.payment.'.$data['decision'], $locked, [
                'invoice_id' => $invoice->id,
                'amount' => $locked->amount,
                'currency' => $locked->currency,
                'review_note' => $data['review_note'] ?? null,
            ]);
        });

        return back()->with('success', 'Payment '.$data['decision'].'d.');
    }

    public function downloadReceipt(BillingPayment $payment): StreamedResponse
    {
        abort_unless(
            is_string($payment->receipt_path)
                && preg_match('/\Abilling-receipts\/[A-Za-z0-9]{40}\.(?:jpg|jpeg|png|pdf)\z/i', $payment->receipt_path) === 1,
            404
        );
        abort_unless(Storage::disk('local')->exists($payment->receipt_path), 404);
        return Storage::disk('local')->download($payment->receipt_path, 'payment-receipt-'.$payment->id.'.'.pathinfo($payment->receipt_path, PATHINFO_EXTENSION));
    }

    private function nextBillingPeriodEnd($start, string $cycle, array $snapshot): \Carbon\Carbon
    {
        $start = \Carbon\Carbon::instance($start->toDateTime());
        $anchorDay = max(1, min(31, (int) ($snapshot['billing_anchor_day'] ?? $start->day)));

        if ($cycle === 'yearly') {
            $anchorMonth = max(1, min(12, (int) ($snapshot['billing_anchor_month'] ?? $start->month)));
            $target = $start->copy()->day(1)->month(1)->month($anchorMonth);
            $target->day(min($anchorDay, $target->daysInMonth));

            if ($target->lessThanOrEqualTo($start)) {
                $target = $start->copy()->addYearNoOverflow()->day(1)->month(1)->month($anchorMonth);
                $target->day(min($anchorDay, $target->daysInMonth));
            }

            return $target;
        }

        $target = $start->copy()->day(1);
        $target->day(min($anchorDay, $target->daysInMonth));

        if ($target->lessThanOrEqualTo($start)) {
            $target = $start->copy()->addMonthNoOverflow()->day(1);
            $target->day(min($anchorDay, $target->daysInMonth));
        }

        return $target;
    }

    private function audit(Request $request, string $event, object $subject, array $metadata): void
    {
        AuditEvent::query()->create([
            'tenant_id' => null,
            'actor_user_id' => $request->user()?->getAuthIdentifier(),
            'event' => $event,
            'subject_type' => class_basename($subject),
            'subject_id' => (string) $subject->getKey(),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 1000),
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
