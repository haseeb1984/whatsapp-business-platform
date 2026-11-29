import { Head, useForm, usePage } from '@inertiajs/react';

type RequestItem = { id: string; package_name_snapshot: string; setup_fee_snapshot: string; currency_snapshot: string; contact_name: string; business_name: string; email: string; phone: string; business_type: string; requirements: string | null; status: string; payment_status: string; internal_notes: string | null; scheduled_at: string | null; created_at: string };
type Props = { requests: { data: RequestItem[]; links: {url:string|null;label:string;active:boolean}[] } };

function RequestEditor({ item }: { item: RequestItem }) {
    const form = useForm({ status: item.status, payment_status: item.payment_status, internal_notes: item.internal_notes || '', scheduled_at: item.scheduled_at ? item.scheduled_at.slice(0,16) : '' });
    function submit(e: React.FormEvent) { e.preventDefault(); form.put('/platform/assisted-onboarding/' + item.id); }
    return <article className="rounded-xl border border-slate-700 bg-slate-900 p-5">
        <div className="flex flex-wrap justify-between gap-3"><div><h2 className="font-semibold">{item.business_name} · {item.contact_name}</h2><p className="mt-1 text-sm text-slate-400">{item.email} · {item.phone}</p><p className="mt-1 text-xs text-slate-500">{item.business_type.replaceAll('_',' ')} · {item.package_name_snapshot} · {item.currency_snapshot} {Number(item.setup_fee_snapshot).toLocaleString()} one-time</p></div><span className="text-xs text-slate-500">Received {new Date(item.created_at).toLocaleString()}</span></div>
        {item.requirements && <p className="mt-3 whitespace-pre-wrap text-sm text-slate-300">{item.requirements}</p>}
        <form onSubmit={submit} className="mt-4 grid gap-3 sm:grid-cols-2">
            <label className="text-sm">Setup status<select value={form.data.status} onChange={e=>form.setData('status',e.target.value)} className="mt-1 w-full rounded border border-slate-700 bg-slate-950 p-2">{['requested','reviewing','scheduled','in_progress','completed','cancelled'].map(x=><option key={x}>{x}</option>)}</select></label>
            <label className="text-sm">Fee record (manual)<select value={form.data.payment_status} onChange={e=>form.setData('payment_status',e.target.value)} className="mt-1 w-full rounded border border-slate-700 bg-slate-950 p-2">{['pending','paid','waived'].map(x=><option key={x}>{x}</option>)}</select></label>
            <label className="text-sm sm:col-span-2">Scheduled at<input type="datetime-local" value={form.data.scheduled_at} onChange={e=>form.setData('scheduled_at',e.target.value)} className="mt-1 w-full rounded border border-slate-700 bg-slate-950 p-2" /></label>
            <label className="text-sm sm:col-span-2">Internal notes<textarea rows={3} value={form.data.internal_notes} onChange={e=>form.setData('internal_notes',e.target.value)} className="mt-1 w-full rounded border border-slate-700 bg-slate-950 p-2" /></label>
            <div className="sm:col-span-2 flex items-center justify-between"><p className="text-xs text-slate-500">Manual record only. No payment is processed.</p><button disabled={form.processing} className="rounded-lg bg-violet-600 px-4 py-2 text-sm font-semibold">Save</button></div>
            {Object.values(form.errors).length > 0 && <p role="alert" className="text-sm text-red-300">{Object.values(form.errors).join(' ')}</p>}
        </form>
    </article>;
}
export default function AssistedOnboardingRequests() {
    const { requests } = usePage<Props>().props;
    return <main className="min-h-screen bg-slate-950 px-5 py-8 text-slate-100"><Head title="Assisted onboarding requests" /><div className="mx-auto max-w-5xl"><a href="/platform" className="text-sm text-violet-300">← Platform operations</a><h1 className="mt-4 text-3xl font-bold">Assisted onboarding requests</h1><p className="mt-2 text-sm text-slate-400">Review enquiries, schedule setup, and record manual fee status. This screen does not collect payments.</p><div className="mt-6 space-y-4">{requests.data.map(item=><RequestEditor key={item.id} item={item} />)}</div><nav className="mt-6 flex flex-wrap gap-2">{requests.links.map((link,i)=><a key={i} href={link.url || '#'} className={'rounded border px-3 py-2 text-sm '+(link.active?'border-violet-500 text-violet-300':'border-slate-700 text-slate-400')} dangerouslySetInnerHTML={{__html:link.label}} />)}</nav></div></main>;
}
