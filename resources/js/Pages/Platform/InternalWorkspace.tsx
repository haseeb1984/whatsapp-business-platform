import { Head, useForm, usePage } from '@inertiajs/react';

type Workspace = { id: string; name: string; slug: string; status: string; created_at: string } | null;
type Props = { workspace: Workspace; defaultOwnerEmail: string };

export default function InternalWorkspace() {
    const { workspace, defaultOwnerEmail } = usePage<Props>().props;
    const form = useForm({ business_name: 'Junction Systems', owner_email: defaultOwnerEmail, timezone: 'Asia/Karachi' });
    function submit(e: React.FormEvent) { e.preventDefault(); form.post('/platform/internal-workspace'); }
    return <main className="min-h-screen bg-slate-950 px-5 py-8 text-slate-100"><Head title="Junction Systems workspace" /><div className="mx-auto max-w-3xl">
        <a href="/platform" className="text-sm text-violet-300 hover:underline">← Platform operations</a>
        <h1 className="mt-4 text-3xl font-bold">Junction Systems business workspace</h1>
        <p className="mt-2 text-sm text-slate-400">This is a first-party tenant using the same business features and tenant isolation as customer workspaces. It is not a Platform Owner data-access bypass.</p>
        {workspace ? <section className="mt-6 rounded-xl border border-emerald-800 bg-slate-900 p-5"><p className="text-sm font-semibold text-emerald-300">Workspace provisioned</p><h2 className="mt-2 text-xl font-semibold">{workspace.name}</h2><p className="mt-1 text-sm text-slate-400">{workspace.slug} · {workspace.status}</p><p className="mt-3 break-all text-xs text-slate-500">Workspace ID: {workspace.id}</p><p className="mt-3 text-sm text-slate-300">The workspace is marked non-billable and protected from ordinary suspension or deletion. Recurring subscription invoicing is not active in this release. Only explicitly assigned members can open it through the normal workspace selector.</p><a href="/workspaces" className="mt-4 inline-flex rounded-lg border border-emerald-700 px-3 py-2 text-sm text-emerald-200 hover:bg-emerald-950">Open business workspace selector</a></section>
        : <form onSubmit={submit} className="mt-6 space-y-4 rounded-xl border border-slate-700 bg-slate-900 p-5">
            <p className="text-sm text-amber-300">Provision once only. Select an existing account that should become the internal business administrator.</p>
            <label className="block text-sm">Workspace name<input required value={form.data.business_name} onChange={e=>form.setData('business_name',e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <label className="block text-sm">Existing user email<input required type="email" value={form.data.owner_email} onChange={e=>form.setData('owner_email',e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /><span className="mt-1 block text-xs text-slate-500">Your signed-in Platform Owner email is prefilled. You can choose another existing verified account. No password or secret is requested.</span></label>
            <label className="block text-sm">Timezone<input required value={form.data.timezone} onChange={e=>form.setData('timezone',e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <button disabled={form.processing} className="rounded-lg bg-violet-600 px-4 py-2 text-sm font-semibold disabled:opacity-50">Provision internal workspace</button>
            {Object.values(form.errors).length > 0 && <p role="alert" className="text-sm text-red-300">{Object.values(form.errors).join(' ')}</p>}
        </form>}
    </div></main>;
}
