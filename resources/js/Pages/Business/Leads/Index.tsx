import { Head, router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

type Lead = {
    id: string;
    title: string | null;
    service_interest: string | null;
    scope_summary: string | null;
    budget: string | null;
    preferred_timeline: string | null;
    status: string;
    customer_name: string | null;
    whatsapp_wa_id: string | null;
    assigned_user_id: number | null;
    assigned_user: string | null;
    conversation_id: string | null;
    proposal_count: number;
    latest_proposal_status: string | null;
    updated_at: string | null;
};

type TeamMember = { id: number; name: string };
type Props = {
    leads: Lead[];
    team_members: TeamMember[];
    can_manage: boolean;
    filters: { status: string; search: string };
};

export default function ProfessionalServiceLeadsIndex({ leads, team_members, can_manage, filters }: Props) {
    const form = useForm({ status: filters.status, search: filters.search });

    function submit(event: FormEvent) {
        event.preventDefault();
        router.get('/business/leads', form.data, { preserveState: true, preserveScroll: true });
    }

    const statusClass = (status: string) => status === 'proposal_pending'
        ? 'bg-amber-100 text-amber-800'
        : status === 'converted'
            ? 'bg-emerald-100 text-emerald-800'
            : status === 'lost'
                ? 'bg-slate-200 text-slate-700'
                : 'bg-blue-100 text-blue-800';

    function assign(leadId: string, value: string) {
        router.post(`/business/leads/${leadId}/assignment`, {
            assigned_user_id: value === '' ? null : Number(value),
        }, { preserveScroll: true });
    }

    function changeStatus(leadId: string, status: 'qualified' | 'lost') {
        router.post(`/business/leads/${leadId}/status`, { status }, { preserveScroll: true });
    }

    return (
        <main className="min-h-screen bg-slate-50 px-5 py-8 sm:px-8">
            <Head title="Project leads" />
            <div className="mx-auto max-w-6xl">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <p className="text-sm font-medium text-blue-700">Professional services</p>
                        <h1 className="mt-1 text-2xl font-bold text-slate-900">Project leads</h1>
                        <p className="mt-1 text-sm text-slate-600">Review customer requirements and prepare proposals. Prices and commitments require staff approval.</p>
                    </div>
                    <a href="/conversations" className="text-sm font-semibold text-blue-700 hover:underline">Conversation inbox →</a>
                </div>

                <form onSubmit={submit} className="mt-6 flex flex-wrap gap-3 rounded-xl border border-slate-200 bg-white p-4">
                    <label className="min-w-52 flex-1 text-sm font-medium text-slate-700">
                        Search leads
                        <input value={form.data.search} onChange={event => form.setData('search', event.target.value)} placeholder="Project, service or customer" className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" />
                    </label>
                    <label className="w-52 text-sm font-medium text-slate-700">
                        Status
                        <select value={form.data.status} onChange={event => form.setData('status', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
                            {['all', 'new', 'qualified', 'proposal_pending', 'converted', 'lost'].map(status => <option key={status} value={status}>{status.replaceAll('_', ' ')}</option>)}
                        </select>
                    </label>
                    <button type="submit" className="self-end rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white">Filter</button>
                </form>

                <div className="mt-5 space-y-3">
                    {leads.length === 0 && <div className="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-500">No project leads match these filters.</div>}
                    {leads.map(lead => (
                        <article key={lead.id} className="rounded-xl border border-slate-200 bg-white p-5">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div className="min-w-0 flex-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h2 className="font-semibold text-slate-900">{lead.title || lead.service_interest || 'Project enquiry'}</h2>
                                        <span className={`rounded-full px-2.5 py-1 text-xs font-semibold ${statusClass(lead.status)}`}>{lead.status.replaceAll('_', ' ')}</span>
                                    </div>
                                    <p className="mt-1 text-sm text-slate-600">{lead.customer_name || 'WhatsApp customer'} · {lead.whatsapp_wa_id || 'No WhatsApp ID'}</p>
                                </div>
                                {lead.conversation_id && <a href={`/conversations/${lead.conversation_id}`} className="text-sm font-semibold text-blue-700 hover:underline">Open conversation →</a>}
                            </div>
                            {lead.scope_summary && <p className="mt-3 whitespace-pre-wrap text-sm leading-6 text-slate-700">{lead.scope_summary}</p>}
                            <div className="mt-4 flex flex-wrap gap-x-6 gap-y-2 border-t border-slate-100 pt-3 text-xs text-slate-500">
                                <span>Service: {lead.service_interest || 'Not classified'}</span>
                                {lead.budget && <span>Budget: {lead.budget}</span>}
                                {lead.preferred_timeline && <span>Timeline: {lead.preferred_timeline}</span>}
                                <span>Assigned: {lead.assigned_user || 'Unassigned'}</span>
                                <span>Proposals: {lead.proposal_count}{lead.latest_proposal_status ? ` · latest ${lead.latest_proposal_status}` : ''}</span>
                            </div>
                            {can_manage && (
                                <div className="mt-4 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3">
                                    <label className="text-xs font-semibold text-slate-600">
                                        Assign to
                                        <select
                                            value={lead.assigned_user_id ?? ''}
                                            onChange={event => assign(lead.id, event.target.value)}
                                            className="ml-2 rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-sm font-normal text-slate-800"
                                        >
                                            <option value="">Unassigned</option>
                                            {team_members.map(member => <option key={member.id} value={member.id}>{member.name}</option>)}
                                        </select>
                                    </label>
                                    {lead.status === 'new' && <button type="button" onClick={() => changeStatus(lead.id, 'qualified')} className="rounded-lg border border-blue-200 px-3 py-1.5 text-xs font-semibold text-blue-700 hover:bg-blue-50">Mark qualified</button>}
                                    {['new', 'qualified'].includes(lead.status) && <button type="button" onClick={() => changeStatus(lead.id, 'lost')} className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-50">Mark lost</button>}
                                </div>
                            )}
                        </article>
                    ))}
                </div>
            </div>
        </main>
    );
}
