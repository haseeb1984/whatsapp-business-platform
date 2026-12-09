import { Head, useForm, usePage } from '@inertiajs/react';

type PaymentMethod = { id: string; name: string; type: string; currency: string; account_title: string | null; account_reference: string | null; instructions: string | null };
type Payment = { id: string; status: string; transaction_reference: string; created_at: string };
type Invoice = { id: string; invoice_number: string; status: string; currency: string; total: string; issued_at: string; due_at: string | null; line_items: { type: string; description: string; quantity: number; unit_price: number; total: number }[]; payments: Payment[] };
type OnboardingPackage = { id: string; name: string; description: string | null; price: string; currency: string; features: string[] };
type Props = { invoices: Invoice[]; methods: PaymentMethod[]; onboardingPackages: OnboardingPackage[]; purchasedPackageIds: string[] };

function PaymentSubmission({ invoice, methods }: { invoice: Invoice; methods: PaymentMethod[] }) {
    const form = useForm<{ billing_payment_method_id: string; transaction_reference: string; receipt: File | null; customer_note: string }>({ billing_payment_method_id: '', transaction_reference: '', receipt: null, customer_note: '' });
    const available = methods.filter(method => method.currency === invoice.currency);
    function submit(event: React.FormEvent) {
        event.preventDefault();
        form.post('/business/billing/invoices/' + invoice.id + '/payments', { forceFormData: true, onSuccess: () => form.reset() });
    }
    return <form onSubmit={submit} className="mt-5 rounded-xl border border-slate-700 bg-slate-950 p-4">
        <h3 className="font-semibold">Submit payment proof</h3>
        {available.length === 0 ? <p className="mt-2 text-sm text-amber-300">No payment method is currently available for {invoice.currency}. Please contact Junction Systems.</p> : <>
            <label className="mt-3 block text-sm">Payment method<select required value={form.data.billing_payment_method_id} onChange={e => form.setData('billing_payment_method_id', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-700 bg-slate-900 px-3 py-2"><option value="">Choose a method</option>{available.map(method => <option key={method.id} value={method.id}>{method.name}</option>)}</select></label>
            {available.filter(method => method.id === form.data.billing_payment_method_id).map(method => <div key={method.id} className="mt-3 rounded-lg bg-slate-900 p-3 text-sm"><p className="font-semibold">{method.account_title}</p><p className="mt-1 break-all">{method.account_reference}</p><p className="mt-2 whitespace-pre-line text-slate-300">{method.instructions}</p></div>)}
            <label className="mt-3 block text-sm">Transaction reference / ID<input required maxLength={160} value={form.data.transaction_reference} onChange={e => form.setData('transaction_reference', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-700 bg-slate-900 px-3 py-2" /></label>
            <label className="mt-3 block text-sm">Receipt (JPG, PNG or PDF; max 5 MB)<input type="file" accept=".jpg,.jpeg,.png,.pdf" onChange={e => form.setData('receipt', e.target.files?.[0] ?? null)} className="mt-1 block w-full text-sm" /></label>
            <label className="mt-3 block text-sm">Note (optional)<textarea rows={2} value={form.data.customer_note} onChange={e => form.setData('customer_note', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-700 bg-slate-900 px-3 py-2" /></label>
            {Object.values(form.errors).length > 0 && <p className="mt-2 text-sm text-rose-300">{Object.values(form.errors).join(' ')}</p>}
            <button disabled={form.processing} className="mt-4 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Submit for verification</button>
        </>}
    </form>;
}


function OnboardingPackagePurchase({ item }: { item: OnboardingPackage }) {
    const form = useForm({ package_id: item.id, phone: '', consent_to_contact: false });
    function submit(event: React.FormEvent) {
        event.preventDefault();
        form.post('/business/billing/assisted-onboarding', { onSuccess: () => form.reset() });
    }
    return <article className="rounded-xl border border-slate-700 bg-slate-900 p-4">
        <h3 className="font-semibold">{item.name}</h3>
        {item.description && <p className="mt-2 text-sm text-slate-400">{item.description}</p>}
        <p className="mt-4 text-xl font-bold">{item.currency} {Number(item.price).toLocaleString()}</p>
        <p className="text-xs text-slate-400">One-time only · Separate from subscription renewal</p>
        {item.features?.length > 0 && <ul className="mt-3 list-disc space-y-1 pl-5 text-sm text-slate-300">{item.features.map((feature, index) => <li key={index}>{feature}</li>)}</ul>}
        <form onSubmit={submit} className="mt-4 space-y-3">
            <label className="block text-sm">Contact phone<input required maxLength={40} value={form.data.phone} onChange={e => form.setData('phone', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2" /></label>
            <label className="flex items-start gap-2 text-xs text-slate-300"><input type="checkbox" required checked={form.data.consent_to_contact} onChange={e => form.setData('consent_to_contact', e.target.checked)} className="mt-0.5" /><span>I agree Junction Systems may contact me to arrange this service.</span></label>
            <button disabled={form.processing} className="mt-4 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Purchase one-time setup</button>
            {Object.values(form.errors).length > 0 && <p className="mt-2 text-sm text-rose-300">{Object.values(form.errors).join(' ')}</p>}
        </form>
    </article>;
}

export default function BillingIndex() {
    const { invoices, methods, onboardingPackages } = usePage<Props>().props;
    return <main className="min-h-screen bg-slate-950 px-5 py-8 text-slate-100 sm:px-8"><Head title="Billing & invoices" /><div className="mx-auto max-w-5xl">
        <a href="/dashboard" className="text-sm text-emerald-300 hover:underline">← Business dashboard</a>
        <h1 className="mt-4 text-3xl font-bold">Billing & invoices</h1>
        <p className="mt-2 text-sm text-slate-400">View invoices, pay Junction WA subscription or one-time onboarding fees, and submit payment proof. Your third-party provider bills remain separate.</p>
        {onboardingPackages.length > 0 && <section className="mt-8"><h2 className="text-xl font-bold">Optional assisted onboarding</h2><p className="mt-2 text-sm text-slate-400">Choose a package whenever you need setup help. This creates a separate one-time invoice; it does not change your subscription or its renewal amount.</p><div className="mt-4 grid gap-4 md:grid-cols-2">{onboardingPackages.map(item => <OnboardingPackagePurchase key={item.id} item={item} />)}</div></section>}
        <div className="mt-6 space-y-5">{invoices.map(invoice => <article key={invoice.id} className="rounded-2xl border border-slate-800 bg-slate-900 p-5">
            <div className="flex flex-wrap items-start justify-between gap-3"><div><h2 className="text-lg font-bold">{invoice.invoice_number}</h2><p className="mt-1 text-xs text-slate-400">Issued {invoice.issued_at} · Due {invoice.due_at || '—'}</p></div><span className="rounded-full border border-slate-700 px-3 py-1 text-xs uppercase">{invoice.status}</span></div>
            <div className="mt-4 divide-y divide-slate-800">{(invoice.line_items || []).map((item, i) => <div key={i} className="flex justify-between gap-3 py-3 text-sm"><div><p className="font-medium">{item.description}</p><p className="text-xs text-slate-500">{item.type === 'onboarding' ? 'One-time onboarding' : 'Subscription'} · Qty {item.quantity}</p></div><p className="whitespace-nowrap tabular-nums">{invoice.currency} {Number(item.total).toLocaleString()}</p></div>)}</div>
            <div className="mt-3 flex justify-end border-t border-slate-700 pt-3 text-lg font-bold">Total: {invoice.currency} {Number(invoice.total).toLocaleString()}</div>
            {invoice.payments.map(payment => <p key={payment.id} className="mt-3 text-xs text-slate-400">Payment {payment.transaction_reference} · {payment.status} · {payment.created_at}</p>)}
            {['unpaid', 'overdue'].includes(invoice.status) && <PaymentSubmission invoice={invoice} methods={methods} />}
        </article>)}
        {invoices.length === 0 && <div className="rounded-2xl border border-dashed border-slate-700 p-8 text-center"><h2 className="font-semibold">No invoices yet</h2><p className="mt-2 text-sm text-slate-400">When Junction Systems issues a subscription or onboarding invoice, it will appear here.</p></div>}</div>
    </div></main>;
}
