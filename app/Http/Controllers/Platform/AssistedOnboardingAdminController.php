<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AssistedOnboardingRequest;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\AuditEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AssistedOnboardingAdminController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Platform/AssistedOnboardingRequests', [
            'requests' => AssistedOnboardingRequest::query()->latest()->paginate(25)->withQueryString(),
            'productFeatureCatalogue' => config('subscription_features.catalogue', []),
            'onboardingFeatureCatalogue' => config('subscription_features.onboarding_catalogue', []),
        ]);
    }

    public function update(Request $request, AssistedOnboardingRequest $onboardingRequest): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['requested', 'reviewing', 'scheduled', 'in_progress', 'completed', 'cancelled'])],
            'payment_status' => ['prohibited'],
            'internal_notes' => ['nullable', 'string', 'max:5000'],
            'scheduled_at' => ['nullable', 'date'],
        ]);

        DB::transaction(function () use ($request, $onboardingRequest, $validated): void {
            $invoiceIds = collect();
            $invoices = collect();
            if ($validated['status'] === 'cancelled' && $onboardingRequest->tenant_id) {
                $invoices = BillingInvoice::query()
                    ->where('tenant_id', $onboardingRequest->tenant_id)
                    ->whereIn('status', ['unpaid', 'overdue'])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->filter(function (BillingInvoice $invoice) use ($onboardingRequest): bool {
                        foreach ($invoice->line_items ?? [] as $item) {
                            if ((string) ($item['onboarding_request_id'] ?? '') === (string) $onboardingRequest->getKey()) {
                                return true;
                            }
                        }

                        return false;
                    })
                    ->values();

                $hasPendingPaymentProof = BillingPayment::query()
                    ->where('tenant_id', $onboardingRequest->tenant_id)
                    ->whereIn('billing_invoice_id', $invoices->pluck('id'))
                    ->where('status', 'pending')
                    ->exists();
                if ($hasPendingPaymentProof) {
                    throw ValidationException::withMessages([
                        'status' => 'Review or reject the pending payment proof before cancelling this onboarding request.',
                    ]);
                }
            }

            $lockedRequest = AssistedOnboardingRequest::query()
                ->whereKey($onboardingRequest->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($validated['status'] === 'cancelled' && $lockedRequest->payment_status === 'paid') {
                throw ValidationException::withMessages([
                    'status' => 'This onboarding request has already been paid. Resolve the payment and any refund separately before changing its status.',
                ]);
            }

            $previousStatus = $lockedRequest->status;
            $previousPaymentStatus = $lockedRequest->payment_status;
            $previousScheduledAt = $lockedRequest->scheduled_at?->toISOString();

            $changes = $validated;
            $changes['completed_at'] = $validated['status'] === 'completed'
                ? ($lockedRequest->completed_at ?? now())
                : null;
            $lockedRequest->update($changes);

            $invoiceAdjustments = [];
            if ($validated['status'] === 'cancelled') {
                foreach ($invoices as $invoice) {
                    if (! in_array($invoice->status, ['unpaid', 'overdue'], true)) {
                        continue;
                    }

                    $lineItems = $invoice->line_items ?? [];
                    $remainingItems = array_values(array_filter(
                        $lineItems,
                        fn (array $item): bool => ($item['onboarding_request_id'] ?? null) !== $lockedRequest->getKey(),
                    ));
                    if (count($remainingItems) === count($lineItems)) {
                        continue;
                    }

                    $previousTotal = (float) $invoice->total;
                    $originalSubtotal = round(array_sum(array_map(
                        fn (array $item): float => (float) ($item['total'] ?? 0),
                        $lineItems,
                    )), 2);
                    $subtotal = round(array_sum(array_map(
                        fn (array $item): float => (float) ($item['total'] ?? 0),
                        $remainingItems,
                    )), 2);
                    // Allocate invoice-level discounts proportionally so cancelling
                    // one line does not transfer its entire discount to other services.
                    $discount = $remainingItems === [] || $originalSubtotal <= 0
                        ? 0.0
                        : round((float) $invoice->discount_total * ($subtotal / $originalSubtotal), 2);
                    $total = max(0, round($subtotal - $discount, 2));
                    $newStatus = $remainingItems === [] ? 'voided' : $invoice->status;

                    $invoice->forceFill([
                        'line_items' => $remainingItems,
                        'subtotal' => $subtotal,
                        'discount_total' => $discount,
                        'total' => $total,
                        'status' => $newStatus,
                        'voided_at' => $remainingItems === [] ? now() : $invoice->voided_at,
                    ])->save();
                    $invoiceAdjustments[] = [
                        'invoice_id' => (string) $invoice->getKey(),
                        'previous_total' => $previousTotal,
                        'new_total' => $total,
                        'new_status' => $newStatus,
                    ];
                }
            }

            AuditEvent::query()->create([
                'tenant_id' => null,
                'actor_user_id' => $request->user()?->getAuthIdentifier(),
                'event' => 'platform.assisted_onboarding.updated',
                'subject_type' => 'assisted_onboarding_request',
                'subject_id' => (string) $lockedRequest->getKey(),
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                'metadata' => [
                    'previous_status' => $previousStatus,
                    'new_status' => $lockedRequest->status,
                    'previous_payment_status' => $previousPaymentStatus,
                    'new_payment_status' => $lockedRequest->payment_status,
                    'scheduled_at_changed' => $previousScheduledAt !== $lockedRequest->scheduled_at?->toISOString(),
                    'internal_notes_changed' => array_key_exists('internal_notes', $lockedRequest->getChanges()),
                    'outstanding_invoice_adjustments' => $invoiceAdjustments,
                ],
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Assisted onboarding request updated. Payment status can only change through invoice payment review.');
    }
}
