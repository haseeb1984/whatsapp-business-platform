<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\BillingPaymentMethod;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BillingPortalController extends Controller
{
    public function index(): Response
    {
        $tenantId = app(TenantContext::class)->id();
        return Inertia::render('Billing/Index', [
            'invoices' => BillingInvoice::query()->where('tenant_id', $tenantId)->with(['payments' => fn ($q) => $q->latest()])->latest('issued_at')->get(),
            'methods' => BillingPaymentMethod::query()->where('is_active', true)->where('is_public', true)->orderBy('sort_order')->get(),
        ]);
    }

    public function submitPayment(Request $request, BillingInvoice $invoice): RedirectResponse
    {
        $tenantId = app(TenantContext::class)->id();
        abort_unless((string) $invoice->tenant_id === (string) $tenantId, 404);
        abort_unless(in_array($invoice->status, ['unpaid', 'overdue'], true), 409, 'This invoice is not awaiting payment.');
        $data = $request->validate([
            'billing_payment_method_id' => ['required', 'uuid', 'exists:billing_payment_methods,id'],
            'transaction_reference' => ['required', 'string', 'max:160'],
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'customer_note' => ['nullable', 'string', 'max:1000'],
        ]);
        $method = BillingPaymentMethod::query()->whereKey($data['billing_payment_method_id'])->where('is_active', true)->where('is_public', true)->firstOrFail();
        abort_unless($method->currency === $invoice->currency, 422, 'Select a payment method that supports this invoice currency.');
        $duplicate = BillingPayment::query()->where('transaction_reference', $data['transaction_reference'])->where('status', '!=', 'rejected')->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['transaction_reference' => 'This transaction reference has already been submitted.']);
        }
        $receiptPath = $request->file('receipt')?->store('billing-receipts', 'local');
        BillingPayment::query()->create([
            'tenant_id' => $tenantId, 'billing_invoice_id' => $invoice->id, 'billing_payment_method_id' => $method->id,
            'submitted_by' => $request->user()->id, 'amount' => $invoice->total, 'currency' => $invoice->currency,
            'transaction_reference' => $data['transaction_reference'], 'receipt_path' => $receiptPath,
            'status' => 'pending', 'customer_note' => $data['customer_note'] ?? null,
        ]);
        return back()->with('success', 'Payment proof submitted. Your subscription will activate after verification.');
    }
}
