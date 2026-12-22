import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

type Hold = { id: string; record_type: string; record_id: string; reason: string; placed_at: string | null; expires_at: string | null; released_at: string | null; active: boolean };
type DeletionRequest = { id: string; customer_id: string; reason: string; status: string; requested_at: string | null; scheduled_for: string | null; completed_at: string | null };

export default function DataGovernance({ holds, recordTypes, deletionRequests }: { holds: Hold[]; recordTypes: string[]; deletionRequests: DeletionRequest[] }) {
    const form = useForm({ record_type: 'customer', record_id: '', reason: '', expires_at: '' });
    const deletionForm = useForm({ customer_id: '', reason: '' });
    function submitHold(event: FormEvent) {
        event.preventDefault();
        form.transform(data => ({ ...data, expires_at: data.expires_at || null })).post('/business/data-governance/holds', { onSuccess: () => form.reset('record_id', 'reason', 'expires_at') });
    }
    function submitDeletion(event: FormEvent) {
        event.preventDefault();
        deletionForm.post('/business/data-governance/deletion-requests', { onSuccess: () => deletionForm.reset() });
    }
    return (
        <main className="min-h-screen bg-slate-50 px-6 py-10">
            <Head title="Data governance" />
            <div className="mx-auto max-w-4xl space-y-6">
                <a href="/business/profile" className="text-sm text-blue-700 hover:underline">← Business profile</a>
                <header>
                    <h1 className="text-3xl font-bold text-slate-900">Data governance</h1>
                    <p className="mt-2 text-slate-600">Manage customer deletion requests and legal holds for this workspace.</p>
                    <div className="mt-3 flex flex-wrap gap-4 text-sm"><a className="font-medium text-blue-700 hover:underline" href="/business/data-export?format=json">Export JSON</a><a className="font-medium text-blue-700 hover:underline" href="/business/data-export?format=csv">Export CSV</a></div>
                </header>
                <form onSubmit={submitDeletion} className="space-y-4 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <h2 className="text-lg font-semibold">Schedule customer data deletion</h2>
                    <p className="text-sm text-slate-600">Record a customer deletion request. A 30-day grace period applies, with a reminder to workspace admins 7 days before processing. Customer messages, profile metadata, reservation notes and identifiable lead/proposal details are anonymized; pending notifications and booking sessions are cancelled; order, invoice, appointment and proposal financial records are retained.</p>
                    <label className="block text-sm font-medium text-slate-700">Customer UUID<input className="mt-1 w-full rounded-lg border px-3 py-2" value={deletionForm.data.customer_id} onChange={e => deletionForm.setData('customer_id', e.target.value)} required />{deletionForm.errors.customer_id && <span className="text-red-600">{deletionForm.errors.customer_id}</span>}</label>
                    <label className="block text-sm font-medium text-slate-700">Reason<textarea className="mt-1 w-full rounded-lg border px-3 py-2" rows={2} maxLength={1000} value={deletionForm.data.reason} onChange={e => deletionForm.setData('reason', e.target.value)} required />{deletionForm.errors.reason && <span className="text-red-600">{deletionForm.errors.reason}</span>}</label>
                    <button disabled={deletionForm.processing} className="rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white disabled:opacity-50">{deletionForm.processing ? 'Scheduling…' : 'Schedule deletion'}</button>
                </form>
                <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white">
                    <div className="border-b px-6 py-4"><h2 className="font-semibold">Customer deletion requests</h2></div>
                    {deletionRequests.length === 0 ? <p className="p-6 text-sm text-slate-500">No customer deletion requests.</p> : <div className="divide-y">{deletionRequests.map(item => (
                        <article key={item.id} className="space-y-2 p-5">
                            <div className="flex flex-wrap items-center justify-between gap-2"><strong className="text-slate-900">Customer {item.customer_id}</strong><span className="text-sm font-medium text-slate-700">{item.status.replace('_', ' ')}</span></div>
                            <p className="text-sm text-slate-600">{item.reason}</p>
                            <p className="text-xs text-slate-500">Scheduled: {item.scheduled_for ?? '—'} · Completed: {item.completed_at ?? '—'}</p>
                            {['scheduled', 'on_hold'].includes(item.status) && <button type="button" onClick={() => deletionForm.delete(`/business/data-governance/deletion-requests/${item.id}`)} className="rounded-lg border border-red-200 px-3 py-1.5 text-sm text-red-700">Cancel request</button>}
                        </article>
                    ))}</div>}
                </section>
                <form onSubmit={submitHold} className="space-y-4 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <h2 className="text-lg font-semibold">Place legal hold</h2>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <label className="text-sm font-medium text-slate-700">Record type<select className="mt-1 w-full rounded-lg border px-3 py-2" value={form.data.record_type} onChange={e => form.setData('record_type', e.target.value)}>{recordTypes.map(type => <option key={type} value={type}>{type.replace('_', ' ')}</option>)}</select>{form.errors.record_type && <span className="text-red-600">{form.errors.record_type}</span>}</label>
                        <label className="text-sm font-medium text-slate-700">Record UUID<input className="mt-1 w-full rounded-lg border px-3 py-2" value={form.data.record_id} onChange={e => form.setData('record_id', e.target.value)} required />{form.errors.record_id && <span className="text-red-600">{form.errors.record_id}</span>}</label>
                    </div>
                    <label className="block text-sm font-medium text-slate-700">Reason<textarea className="mt-1 w-full rounded-lg border px-3 py-2" rows={3} maxLength={1000} value={form.data.reason} onChange={e => form.setData('reason', e.target.value)} required />{form.errors.reason && <span className="text-red-600">{form.errors.reason}</span>}</label>
                    <label className="block text-sm font-medium text-slate-700">Expiry (optional)<input type="datetime-local" className="mt-1 block rounded-lg border px-3 py-2" value={form.data.expires_at} onChange={e => form.setData('expires_at', e.target.value)} />{form.errors.expires_at && <span className="text-red-600">{form.errors.expires_at}</span>}</label>
                    <button disabled={form.processing} className="rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white disabled:opacity-50">{form.processing ? 'Saving…' : 'Place hold'}</button>
                </form>
                <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white">
                    <div className="border-b px-6 py-4"><h2 className="font-semibold">Recent legal holds</h2></div>
                    {holds.length === 0 ? <p className="p-6 text-sm text-slate-500">No legal holds have been recorded.</p> : <div className="divide-y">{holds.map(hold => (
                        <article key={hold.id} className="space-y-2 p-5">
                            <div className="flex flex-wrap items-center justify-between gap-2"><strong className="text-slate-900">{hold.record_type} · {hold.record_id}</strong><span className={hold.active ? 'text-sm font-medium text-amber-700' : 'text-sm text-slate-500'}>{hold.active ? 'Active' : 'Released / expired'}</span></div>
                            <p className="text-sm text-slate-600">{hold.reason}</p><p className="text-xs text-slate-500">Placed {hold.placed_at ?? '—'} · Expires {hold.expires_at ?? 'Never'}</p>
                            {hold.active && <button type="button" onClick={() => form.delete(`/business/data-governance/holds/${hold.id}`)} className="rounded-lg border border-red-200 px-3 py-1.5 text-sm text-red-700">Release hold</button>}
                        </article>
                    ))}</div>}
                </section>
            </div>
        </main>
    );
}