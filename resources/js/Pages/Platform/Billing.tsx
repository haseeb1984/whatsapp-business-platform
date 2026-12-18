import { Head, useForm, usePage } from '@inertiajs/react';

type Tenant = { id: string; name: string };
type Plan = { id: string; name: string; currency: string; monthly_price: string | number | null; yearly_price: string | number | null };
type Method = { id: string; name: string; type: string; currency: string; account_title: string | null; account_reference: string | null; instructions: string | null; is_active: boolean; is_public: boolean; sort_order: number };
type Invoice = { id: string; invoice_number: string; status: string; currency: string; total: string | number; due_at: string | null; tenant: Tenant };
type Payment = { id: string; status: string; amount: string | number; currency: string; transaction_reference: string; receipt_path: string | null; customer_note: string | null; review_note: string | null; created_at: string; tenant: Tenant; invoice: Invoice };
type Props = { tenants: Tenant[]; plans: Plan[]; methods: Method[]; invoices: Invoice[]; payments: Payment[] };

const inputClass = 'mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-slate-100';
const buttonClass = 'rounded-lg bg-cyan-600 px-4 py-2 text-sm font-semibold text-white hover:bg-cyan-500 disabled:opacity-50';

function InvoiceForm({ tenants, plans }: { tenants: Tenant[]; plans: Plan[] }) {
    const form = useForm({ tenant_id: '', plan_id: '', billing_cycle: 'monthly', currency: 'PKR', due_at: '', onboarding_fee: '', onboarding_description: 'Assisted onboarding · one-time', notes: '' });
    function submit(e: React.FormEvent) { e.preventDefault(); form.post('/platform/billing/invoices', { onSuccess: () => form.reset('plan_id', 'onboarding_fee', 'notes') }); }
    return <form onSubmit={submit} className="space-y-3 rounded-2xl border border-slate-800 bg-slate-900 p-5">
        <h2 className="text-lg font-bold">Create customer invoice</h2>
        <label className="block text-sm">Business / tenant<select className={inputClass} required value={form.data.tenant_id} onChange={e => form.setData('tenant_id', e.target.value)}><option value="">Select tenant</option>{tenants.map(t => <option key={t.id} value={t.id}>{t.name}</option>)}</select></label>
        <div className="grid gap-3 sm:grid-cols-2">
            <label className="block text-sm">Subscription plan<select className={inputClass} value={form.data.plan_id} onChange={e => { const p = plans.find(x => x.id === e.target.value); form.setData(d => ({ ...d, plan_id: e.target.value, currency: p?.currency ?? d.currency })); }}><option value="">No subscription line</option>{plans.map(p => <option key={p.id} value={p.id}>{p.name} ({p.currency})</option>)}</select></label>
            <label className="block text-sm">Billing cycle<select className={inputClass} value={form.data.billing_cycle} onChange={e => form.setData('billing_cycle', e.target.value)}><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select></label>
            <label className="block text-sm">Currency<input className={inputClass} maxLength={3} required value={form.data.currency} onChange={e => form.setData('currency', e.target.value.toUpperCase())} /></label>
            <label className="block text-sm">Due date<input className={inputClass} type="date" value={form.data.due_at} onChange={e => form.setData('due_at', e.target.value)} /></label>
            <label className="block text-sm">Optional one-time onboarding fee<input className={inputClass} type="number" min="0" step="0.01" value={form.data.onboarding_fee} onChange={e => form.setData('onboarding_fee', e.target.value)} /></label>
            <label className="block text-sm">Onboarding description<input className={inputClass} value={form.data.onboarding_description} onChange={e => form.setData('onboarding_description', e.target.value)} /></label>
        </div>
        <label className="block text-sm">Invoice notes<textarea className={inputClass} rows={2} value={form.data.notes} onChange={e => form.setData('notes', e.target.value)} /></label>
        {Object.values(form.errors).length > 0 && <p className="text-sm text-rose-300">{Object.values(form.errors).join(' ')}</p>}
        <button className={buttonClass} disabled={form.processing}>Create invoice</button>
    </form>;
}

function PaymentReviewButtons({ paymentId }: { paymentId: string }) {
    const approve = useForm({ decision: 'approve', review_note: '' });
    const reject = useForm({ decision: 'reject', review_note: '' });
    return <div className="w-full space-y-2">
        <label className="block text-xs text-slate-400">Review note (optional)
            <textarea rows={2} maxLength={1000} value={approve.data.review_note} onChange={event => {
                approve.setData('review_note', event.target.value);
                reject.setData('review_note', event.target.value);
            }} className={inputClass} placeholder="Explain the decision or what the customer should correct." />
        </label>
        <div className="flex flex-wrap gap-2">
            <button type="button" disabled={approve.processing || reject.processing} onClick={() => approve.post('/platform/billing/payments/' + paymentId + '/review')} className={buttonClass}>Approve payment</button>
            <button type="button" disabled={approve.processing || reject.processing} onClick={() => reject.post('/platform/billing/payments/' + paymentId + '/review')} className="rounded-lg border border-rose-700 px-4 py-2 text-sm text-rose-300">Reject</button>
        </div>
        {Object.values(approve.errors).length > 0 && <p role="alert" className="text-xs text-rose-300">{Object.values(approve.errors).join(' ')}</p>}
        {Object.values(reject.errors).length > 0 && <p role="alert" className="text-xs text-rose-300">{Object.values(reject.errors).join(' ')}</p>}
    </div>;
}

function MethodForm() {
    const form = useForm({ name: '', type: 'bank_transfer', currency: 'PKR', account_title: '', account_reference: '', instructions: '', is_active: true, is_public: true, sort_order: 0 });
    function submit(e: React.FormEvent) { e.preventDefault(); form.post('/platform/billing/payment-methods', { onSuccess: () => form.reset() }); }
    return <form onSubmit={submit} className="space-y-3 rounded-2xl border border-slate-800 bg-slate-900 p-5">
        <h2 className="text-lg font-bold">Add manual payment method</h2>
        <div className="grid gap-3 sm:grid-cols-2">
            <label className="block text-sm">Display name<input required className={inputClass} value={form.data.name} onChange={e => form.setData('name', e.target.value)} placeholder="Bank transfer / Easypaisa" /></label>
            <label className="block text-sm">Type<select className={inputClass} value={form.data.type} onChange={e => form.setData('type', e.target.value)}><option value="bank_transfer">Bank transfer</option><option value="easypaisa">Easypaisa</option><option value="jazzcash">JazzCash</option><option value="payoneer">Payoneer</option><option value="other">Other</option></select></label>
            <label className="block text-sm">Currency<input required maxLength={3} className={inputClass} value={form.data.currency} onChange={e => form.setData('currency', e.target.value.toUpperCase())} /></label>
            <label className="block text-sm">Account title<input className={inputClass} value={form.data.account_title} onChange={e => form.setData('account_title', e.target.value)} /></label>
            <label className="block text-sm sm:col-span-2">Account / wallet number / IBAN<input className={inputClass} value={form.data.account_reference} onChange={e => form.setData('account_reference', e.target.value)} /></label>
        </div>
        <label className="block text-sm">Payment instructions<textarea rows={3} className={inputClass} value={form.data.instructions} onChange={e => form.setData('instructions', e.target.value)} placeholder="Tell customers how to pay and what reference to provide." /></label>
        <div className="flex flex-wrap gap-5 text-sm"><label className="flex items-center gap-2"><input type="checkbox" checked={form.data.is_active} onChange={e => form.setData('is_active', e.target.checked)} />Active</label><label className="flex items-center gap-2"><input type="checkbox" checked={form.data.is_public} onChange={e => form.setData('is_public', e.target.checked)} />Visible to customers</label></div>
        {Object.values(form.errors).length > 0 && <p className="text-sm text-rose-300">{Object.values(form.errors).join(' ')}</p>}
        <button className={buttonClass} disabled={form.processing}>Save payment method</button>
    </form>;
}

export default function PlatformBilling() {
    const { tenants, plans, methods, invoices, payments } = usePage<Props>().props;
    return <main className="min-h-screen bg-slate-950 px-4 py-8 text-slate-100 sm:px-8"><Head title="Platform billing" /><div className="mx-auto max-w-7xl">
        <a href="/platform" className="text-sm text-cyan-300 hover:underline">← Platform dashboard</a>
        <h1 className="mt-4 text-3xl font-bold">Manual billing & payments</h1>
        <p className="mt-2 text-sm text-slate-400">Create invoices, publish bank or wallet payment instructions, and manually verify customer payment proofs. No live payment gateway is connected.</p>
        <div className="mt-7 grid gap-5 xl:grid-cols-2"><InvoiceForm tenants={tenants} plans={plans} /><MethodForm /></div>
        <section className="mt-8"><h2 className="mb-3 text-xl font-bold">Configured payment methods</h2><div className="grid gap-3 md:grid-cols-2">{methods.map(m => <article key={m.id} className="rounded-xl border border-slate-800 bg-slate-900 p-4"><div className="flex justify-between gap-3"><strong>{m.name}</strong><span className="text-xs text-slate-400">{m.currency} · {m.is_active ? 'Active' : 'Inactive'} · {m.is_public ? 'Public' : 'Private'}</span></div><p className="mt-1 text-sm">{m.account_title} · {m.account_reference}</p><p className="mt-2 whitespace-pre-line text-xs text-slate-400">{m.instructions}</p></article>)}{methods.length === 0 && <p className="text-sm text-slate-400">No payment methods configured yet.</p>}</div></section>
        <section className="mt-8"><h2 className="mb-3 text-xl font-bold">Payment proof review</h2><div className="space-y-3">{payments.map(p => <article key={p.id} className="rounded-xl border border-slate-800 bg-slate-900 p-4"><div className="flex flex-wrap items-start justify-between gap-3"><div><strong>{p.tenant?.name ?? 'Business'} · {p.invoice?.invoice_number ?? 'Invoice'}</strong><p className="mt-1 text-sm text-slate-300">{p.currency} {Number(p.amount).toLocaleString()} · Ref: {p.transaction_reference}</p><p className="text-xs text-slate-500">{p.created_at} · {p.status}</p>{p.customer_note && <p className="mt-2 text-sm text-slate-400">Customer note: {p.customer_note}</p>}{p.receipt_path && <a className="mt-2 inline-block text-sm text-cyan-300 hover:underline" href={'/platform/billing/payments/' + p.id + '/receipt'}>View/download receipt</a>}</div>
            {p.status === 'pending' && <PaymentReviewButtons paymentId={p.id} />}
        </div>{p.review_note && <p className="mt-2 text-xs text-slate-400">Review note: {p.review_note}</p>}</article>)}{payments.length === 0 && <p className="text-sm text-slate-400">No payment submissions yet.</p>}</div></section>
        <section className="mt-8"><h2 className="mb-3 text-xl font-bold">Recent invoices</h2><div className="overflow-x-auto rounded-xl border border-slate-800"><table className="w-full text-left text-sm"><thead className="bg-slate-900 text-slate-400"><tr><th className="p-3">Invoice</th><th className="p-3">Business</th><th className="p-3">Amount</th><th className="p-3">Due</th><th className="p-3">Status</th></tr></thead><tbody>{invoices.map(i => <tr key={i.id} className="border-t border-slate-800"><td className="p-3">{i.invoice_number}</td><td className="p-3">{i.tenant?.name}</td><td className="p-3">{i.currency} {Number(i.total).toLocaleString()}</td><td className="p-3">{i.due_at ?? '—'}</td><td className="p-3 uppercase">{i.status}</td></tr>)}</tbody></table></div></section>
    </div></main>;
}
