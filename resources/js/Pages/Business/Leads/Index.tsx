import { Head, router, useForm } from '@inertiajs/react';
import React, { useEffect, useState } from 'react';
import type { FormEvent } from 'react';

type Proposal = {
    id: string;
    revision: number;
    title: string;
    scope_summary: string;
    line_items: { description: string; quantity: number; unit_amount: string; line_total: string }[];
    subtotal_amount: string;
    tax_amount: string;
    total_amount: string;
    currency: string;
    status: string;
    delivery_status: string | null;
    valid_until: string | null;
};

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
    service_window_open: boolean;
    proposal_count: number;
    latest_proposal_status: string | null;
    proposals: Proposal[];
    updated_at: string | null;
};

type TeamMember = { id: number; name: string };
type ApprovedTemplate = { id: string; name: string; language: string; components: { type?: string; text?: string }[] | null };
function ProposalTemplateSender({ proposalId, templates }: { proposalId: string; templates: ApprovedTemplate[] }) {
    const [templateId, setTemplateId] = useState('');
    const selected = templates.find(template => template.id === templateId);
    const body = selected?.components?.find(component => (component.type || '').toUpperCase() === 'BODY')?.text || '';
    const matches = [...body.matchAll(/\{\{\s*(\d+)\s*\}\}/g)];
    const count = matches.length ? Math.max(...matches.map(match => Number(match[1]))) : 0;
    const [parameters, setParameters] = useState<string[]>([]);
    useEffect(() => setParameters(Array.from({ length: count }, () => '')), [templateId, count]);
    return (
        <details className="mt-3 rounded-md bg-slate-50 p-2">
            <summary className="cursor-pointer text-xs font-semibold text-blue-700">Send with approved template (outside 24-hour window)</summary>
            <div className="mt-2 grid gap-2 sm:grid-cols-2">
                <label className="text-xs font-medium text-slate-600">Approved template
                    <select value={templateId} onChange={event => setTemplateId(event.target.value)} className="mt-1 w-full rounded border border-slate-300 bg-white px-2 py-1.5 text-xs">
                        <option value="">Choose template…</option>
                        {templates.map(template => <option key={template.id} value={template.id}>{template.name} ({template.language})</option>)}
                    </select>
                </label>
                {selected && Array.from({ length: count }, (_, index) => (
                    <label key={index} className="text-xs font-medium text-slate-600">Template value {index + 1}
                        <input value={parameters[index] || ''} maxLength={1024} onChange={event => setParameters(current => current.map((value, position) => position === index ? event.target.value : value))} className="mt-1 w-full rounded border border-slate-300 bg-white px-2 py-1.5 text-xs" />
                    </label>
                ))}
                <button type="button" disabled={!selected || parameters.some(value => !value.trim())} onClick={() => router.post(`/business/proposals/${proposalId}/send`, { template_id: templateId, template_parameters: parameters }, { preserveScroll: true })} className="rounded bg-slate-800 px-3 py-2 text-xs font-semibold text-white disabled:opacity-50">Queue approved template</button>
            </div>
            <p className="mt-1 text-xs text-slate-500">Only tenant-owned, Meta-approved templates on an active connection are listed. Enter values in placeholder order.</p>
        </details>
    );
}

type Props = {
    leads: Lead[];
    team_members: TeamMember[];
    can_manage: boolean;
    approved_templates: ApprovedTemplate[];
    filters: { status: string; search: string };
};

function ProposalComposer({ lead }: { lead: Lead }) {
    const form = useForm({
        title: lead.title || lead.service_interest || 'Project proposal',
        scope_summary: lead.scope_summary || '',
        currency: 'PKR',
        line_items: [{ description: lead.service_interest || 'Professional services', quantity: 1, unit_amount: '0.00' }],
        tax_amount: '0.00',
        valid_until: '',
    });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform(data => ({ ...data, valid_until: data.valid_until || null }));
        form.post(`/business/leads/${lead.id}/proposals`, { preserveScroll: true });
    }

    return (
        <details className="mt-4 rounded-lg border border-slate-200 bg-slate-50">
            <summary className="cursor-pointer px-3 py-2.5 text-sm font-semibold text-blue-700">Create proposal draft</summary>
            <form onSubmit={submit} className="grid gap-3 border-t border-slate-200 p-3 sm:grid-cols-2">
                <label className="text-xs font-semibold text-slate-600">Proposal title
                    <input required maxLength={180} value={form.data.title} onChange={event => form.setData('title', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal text-slate-900" />
                </label>
                <label className="text-xs font-semibold text-slate-600">Currency (ISO code)
                    <input required minLength={3} maxLength={3} value={form.data.currency} onChange={event => form.setData('currency', event.target.value.toUpperCase())} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal text-slate-900" />
                </label>
                <label className="text-xs font-semibold text-slate-600 sm:col-span-2">Scope of work
                    <textarea required maxLength={10000} rows={3} value={form.data.scope_summary} onChange={event => form.setData('scope_summary', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal text-slate-900" />
                </label>
                <label className="text-xs font-semibold text-slate-600">Line item
                    <input required maxLength={500} value={form.data.line_items[0].description} onChange={event => form.setData('line_items', [{ ...form.data.line_items[0], description: event.target.value }])} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal text-slate-900" />
                </label>
                <label className="text-xs font-semibold text-slate-600">Quantity
                    <input required type="number" min="1" max="10000" step="1" value={form.data.line_items[0].quantity} onChange={event => form.setData('line_items', [{ ...form.data.line_items[0], quantity: Number(event.target.value) }])} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal text-slate-900" />
                </label>
                <label className="text-xs font-semibold text-slate-600">Unit amount
                    <input required inputMode="decimal" pattern="\\d+(?:\\.\\d{1,2})?" value={form.data.line_items[0].unit_amount} onChange={event => form.setData('line_items', [{ ...form.data.line_items[0], unit_amount: event.target.value }])} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal text-slate-900" />
                </label>
                <label className="text-xs font-semibold text-slate-600">Tax amount
                    <input inputMode="decimal" pattern="\\d+(?:\\.\\d{1,2})?" value={form.data.tax_amount} onChange={event => form.setData('tax_amount', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal text-slate-900" />
                </label>
                <label className="text-xs font-semibold text-slate-600">Valid until (optional)
                    <input type="date" value={form.data.valid_until} onChange={event => form.setData('valid_until', event.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-normal text-slate-900" />
                </label>
                {form.errors.proposal && <p className="text-xs text-red-700 sm:col-span-2">{form.errors.proposal}</p>}
                {form.errors.line_items && <p className="text-xs text-red-700 sm:col-span-2">{form.errors.line_items}</p>}
                <div className="sm:col-span-2">
                    <button type="submit" disabled={form.processing} className="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{form.processing ? 'Saving…' : 'Save draft'}</button>
                    <p className="mt-2 text-xs text-slate-500">Drafts are internal only. A manager must approve before WhatsApp delivery is queued.</p>
                </div>
            </form>
        </details>
    );
}

export default function ProfessionalServiceLeadsIndex({ leads, team_members, can_manage, approved_templates, filters }: Props) {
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
                            </div>

                            {lead.proposals.length > 0 && (
                                <div className="mt-4 space-y-2">
                                    <h3 className="text-xs font-bold uppercase tracking-wide text-slate-500">Proposal revisions</h3>
                                    {lead.proposals.map(proposal => (
                                        <div key={proposal.id} className="rounded-lg border border-slate-200 p-3">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <div>
                                                    <p className="text-sm font-semibold text-slate-800">{proposal.title} · v{proposal.revision}</p>
                                                    <p className="text-xs text-slate-500">{proposal.total_amount} {proposal.currency} · {proposal.status === 'queued' ? 'awaiting WhatsApp delivery' : proposal.status === 'delivery_unknown' ? 'delivery outcome unknown — verify before retry' : proposal.status.replaceAll('_', ' ')}{proposal.delivery_status ? ` · WhatsApp ${proposal.delivery_status}` : ''}{proposal.valid_until ? ` · valid until ${proposal.valid_until}` : ''}</p>
                                                </div>
                                                <div className="flex gap-2">
                                                    {can_manage && proposal.status === 'draft' && <button type="button" onClick={() => router.post(`/business/proposals/${proposal.id}/approve`, {}, { preserveScroll: true })} className="rounded-lg border border-blue-200 px-3 py-1.5 text-xs font-semibold text-blue-700">Approve</button>}
                                                    {can_manage && proposal.status === 'approved' && lead.service_window_open && <button type="button" onClick={() => router.post(`/business/proposals/${proposal.id}/send`, {}, { preserveScroll: true })} className="rounded-lg bg-blue-700 px-3 py-1.5 text-xs font-semibold text-white">Send via WhatsApp</button>}
                                                </div>
                                            </div>
                                            {can_manage && proposal.status === 'delivery_unknown' && (
                                                <div className="mt-2 rounded-md border border-amber-200 bg-amber-50 p-3">
                                                    <p className="text-xs text-amber-900">Check the message in Meta Business Manager before choosing. This decision controls whether the proposal can be resent.</p>
                                                    <div className="mt-2 flex flex-wrap gap-2">
                                                        <button type="button" onClick={() => { if (window.confirm('Confirm that Meta accepted this proposal message?')) router.post(`/business/proposals/${proposal.id}/reconcile`, { outcome: 'sent' }, { preserveScroll: true }); }} className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700">Confirm sent</button>
                                                        <button type="button" onClick={() => { if (window.confirm('Confirm that Meta did not accept this proposal message? This will allow another send attempt.')) router.post(`/business/proposals/${proposal.id}/reconcile`, { outcome: 'not_sent' }, { preserveScroll: true }); }} className="rounded-lg bg-amber-700 px-3 py-1.5 text-xs font-semibold text-white">Confirm not sent</button>
                                                    </div>
                                                </div>
                                            )}
                                            {can_manage && proposal.status === 'approved' && !lead.service_window_open && approved_templates.length > 0 && (
                                                <ProposalTemplateSender proposalId={proposal.id} templates={approved_templates} />
                                            )}
                                            {can_manage && proposal.status === 'approved' && !lead.service_window_open && approved_templates.length === 0 && (
                                                <p className="mt-2 text-xs text-amber-700">The 24-hour service window is closed. Sync a Meta-approved template before sending this proposal.</p>
                                            )}
                                            <p className="mt-2 whitespace-pre-wrap text-xs text-slate-600">{proposal.scope_summary}</p>
                                            <ul className="mt-2 space-y-1 text-xs text-slate-600">
                                                {proposal.line_items.map((item, index) => <li key={index}>{item.description} × {item.quantity}: {item.line_total} {proposal.currency}</li>)}
                                            </ul>
                                        </div>
                                    ))}
                                </div>
                            )}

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
                            {!['converted', 'lost'].includes(lead.status) && <ProposalComposer lead={lead} />}
                        </article>
                    ))}
                </div>
            </div>
        </main>
    );
}
