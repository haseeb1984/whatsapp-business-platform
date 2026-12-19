<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\BillingPaymentMethod;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            'invoices' => BillingInvoice::query()->where('tenant_id', $tenantId)->with(['payments' => fn ($q) => $q->select(['id', 'billing_invoice_id', 'status', 'transaction_reference', 'created_at', 'review_note'])->latest()])->latest('issued_at')->get(),
            'methods' => BillingPaymentMethod::query()->where('is_active', true)->where('is_public', true)->orderBy('sort_order')->get(),
        ]);
    }

    public function submitPayment(Request $request, BillingInvoice $invoice): RedirectResponse
    {
        $tenantId = app(TenantContext::class)->id();
        abort_unless((string) $invoice->tenant_id === (string) $tenantId, 404);

        $data = $request->validate([
            'billing_payment_method_id' => ['required', 'uuid', 'exists:billing_payment_methods,id'],
            'transaction_reference' => ['required', 'string', 'max:160'],
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'customer_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $receiptPath = $request->file('receipt')?->store('billing-receipts', 'local');
        if ($request->hasFile('receipt') && ! is_string($receiptPath)) {
            throw ValidationException::withMessages(['receipt' => 'The receipt could not be saved. Please retry.']);
        }

        try {
            DB::transaction(function () use ($invoice, $tenantId, $request, $data, $receiptPath): void {
                $lockedInvoice = BillingInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                abort_unless((string) $lockedInvoice->tenant_id === (string) $tenantId, 404);
                abort_unless(in_array($lockedInvoice->status, ['unpaid', 'overdue'], true), 409, 'This invoice is not awaiting payment.');
                abort_if(BillingPayment::query()->where('billing_invoice_id', $lockedInvoice->id)->where('status', 'pending')->exists(), 409, 'Payment proof is already awaiting review for this invoice.');

                $method = BillingPaymentMethod::query()
                    ->whereKey($data['billing_payment_method_id'])
                    ->where('is_active', true)
                    ->where('is_public', true)
                    ->lockForUpdate()
                    ->firstOrFail();
                abort_unless(strtoupper($method->currency) === strtoupper($lockedInvoice->currency), 422, 'Select a payment method that supports this invoice currency.');

                $duplicate = BillingPayment::query()
                    ->where('transaction_reference', trim($data['transaction_reference']))
                    ->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages(['transaction_reference' => 'This transaction reference has already been submitted. Use a new reference if your previous submission was rejected.']);
                }

                BillingPayment::query()->create([
                    'tenant_id' => $tenantId,
                    'billing_invoice_id' => $lockedInvoice->id,
                    'billing_payment_method_id' => $method->id,
                    'submitted_by' => $request->user()->id,
                    'amount' => $lockedInvoice->total,
                    'currency' => strtoupper($lockedInvoice->currency),
                    'transaction_reference' => trim($data['transaction_reference']),
                    'receipt_path' => $receiptPath,
                    'status' => 'pending',
                    'customer_note' => $data['customer_note'] ?? null,
                ]);
            });
        } catch (QueryException $exception) {
            if ($receiptPath) {
                Storage::disk('local')->delete($receiptPath);
            }
            if (str_contains(strtolower($exception->getMessage()), 'transaction_reference')) {
                throw ValidationException::withMessages(['transaction_reference' => 'This transaction reference has already been submitted.']);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            if ($receiptPath) {
                Storage::disk('local')->delete($receiptPath);
            }
            throw $exception;
        }

        return back()->with('success', 'Payment proof submitted. Your subscription will activate after verification.');
    }
}
