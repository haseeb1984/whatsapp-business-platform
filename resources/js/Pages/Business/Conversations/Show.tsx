import FormErrorSummary from '../../../Components/FormErrorSummary';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect } from 'react';

type DeliveryReview = { outcome: string; reason: string; actor_user_id: number; reviewed_at: string };
type Message = { id: string; direction: string; message_type: string; body: string | null; delivery_status: string; manual_reconciliation: DeliveryReview | null; sent_at: string | null; media_url: string | null };
type Note = { id: string; body: string; author: string; created_at: string | null };
type TeamMember = { id: number; name: string; email: string };
type Conversation = {
    id: string; customer_name: string | null; whatsapp_wa_id: string; status: string; automation_state: string;
    assigned_user_id: number | null; assigned_user_name: string | null; handover_requested_at: string | null; handover_reason: string | null; labels: string[];
};
const deliveryLabels: Record<string, string> = {
    pending: 'Queued',
    sending: 'Sending',
    sent: 'Sent',
    delivered: 'Delivered',
    read: 'Read',
    failed: 'Failed',
    unknown: 'Delivery status unknown',
    received: 'Received',
};

type Props = {
    conversation: Conversation; messages: Message[]; notes: Note[]; team_members: TeamMember[];
    current_user_id: number; current_user_role: string;
};

export default function ConversationShow() {
    const { conversation, messages, notes, team_members, current_user_id, current_user_role } = usePage<Props>().props;
    const reply = useForm({ body: '' });
    const note = useForm({ body: '' });
    const assignment = useForm({ assigned_user_id: conversation.assigned_user_id ? String(conversation.assigned_user_id) : '' });
    const labelsForm = useForm({ labels_text: (conversation.labels || []).join(', ') });

    useEffect(() => {
        const refresh = () => {
            if (document.visibilityState === 'visible' && !reply.processing && !note.processing && !assignment.processing && !labelsForm.processing) {
                router.reload({ only: ['conversation', 'messages', 'notes'], preserveState: true, preserveScroll: true });
            }
        };
        const interval = window.setInterval(refresh, 8000);
        return () => window.clearInterval(interval);
    }, [reply.processing, note.processing, assignment.processing, labelsForm.processing]);

    const isOwner = conversation.assigned_user_id === current_user_id;
    const isAdmin = current_user_role === 'business_admin';
    const canReviewDelivery = isAdmin || current_user_role === 'manager';
    const humanActive = conversation.automation_state === 'HUMAN_ACTIVE' && isOwner;
    const canTake = conversation.status === 'open'
        && conversation.automation_state !== 'HUMAN_ACTIVE'
        && (!conversation.assigned_user_id || isAdmin || isOwner);

    function submitReply(event: FormEvent) {
        event.preventDefault();
        reply.post('/conversations/' + conversation.id + '/reply', { onSuccess: () => reply.reset() });
    }
    function submitNote(event: FormEvent) {
        event.preventDefault();
        note.post('/conversations/' + conversation.id + '/notes', { onSuccess: () => note.reset() });
    }
    function assign(event: FormEvent) {
        event.preventDefault();
        assignment.put('/conversations/' + conversation.id + '/assign');
    }
    function saveLabels(event: FormEvent) {
        event.preventDefault();
        labelsForm.transform(data => ({ labels: data.labels_text.split(',').map(label => label.trim()).filter(Boolean) }));
        labelsForm.put('/conversations/' + conversation.id + '/labels');
    }

    const field = 'mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-slate-900';
    return (
        <main className="min-h-screen bg-slate-50 px-5 py-8 sm:px-8">
            <Head title="Customer conversation" />
            <div className="mx-auto max-w-5xl">
                <a href="/conversations" className="text-sm text-blue-700 hover:underline">← Conversation inbox</a>
                <div className="mt-4 rounded-xl border border-slate-200 bg-white p-5">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div><h1 className="text-2xl font-bold text-slate-900">{conversation.customer_name || conversation.whatsapp_wa_id}</h1><p className="mt-1 text-sm text-slate-500">{conversation.whatsapp_wa_id}</p><p className="mt-2 text-sm text-slate-600">Assigned to: {conversation.assigned_user_name || 'Nobody'}</p></div>
                        <div className="flex flex-wrap gap-2"><span className="rounded-full bg-slate-100 px-3 py-1 text-sm text-slate-700">{conversation.status}</span><span className="rounded-full bg-amber-100 px-3 py-1 text-sm text-amber-800">{conversation.automation_state.replaceAll('_', ' ')}</span></div>
                    </div>
                    {conversation.handover_reason && <p className="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">Handover reason: {conversation.handover_reason}</p>}
                    <div className="mt-5 flex flex-wrap gap-2">
                        {canTake && <button onClick={() => router.post('/conversations/' + conversation.id + '/take')} className="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white">Take over conversation</button>}
                        {conversation.status === 'open' && humanActive && <button onClick={() => router.post('/conversations/' + conversation.id + '/release')} className="rounded-lg border border-emerald-300 px-4 py-2 text-sm font-semibold text-emerald-800">Release to automation</button>}
                        {conversation.status === 'open' && conversation.automation_state === 'AUTO_ACTIVE' && <button onClick={() => router.post('/conversations/' + conversation.id + '/handover', { reason: 'Requested by team member' })} className="rounded-lg border border-amber-300 px-4 py-2 text-sm font-semibold text-amber-800">Pause automation / request staff</button>}
                        {isAdmin && conversation.status === 'open' && <button onClick={() => router.post('/conversations/' + conversation.id + '/close')} className="rounded-lg border border-slate-300 px-4 py-2 text-sm text-slate-700">Close conversation</button>}
                        {isAdmin && conversation.status === 'closed' && <button onClick={() => router.post('/conversations/' + conversation.id + '/reopen')} className="rounded-lg border border-blue-300 px-4 py-2 text-sm text-blue-800">Reopen for staff</button>}
                    </div>
                    <form onSubmit={saveLabels} className="mt-5 border-t border-slate-100 pt-4">
                        <FormErrorSummary errors={labelsForm.errors} />
                        <label className="block text-sm font-medium text-slate-700">Conversation labels <span className="font-normal text-slate-500">(comma-separated, up to 10)</span>
                            <input className={field} maxLength={500} value={labelsForm.data.labels_text} onChange={event => labelsForm.setData('labels_text', event.target.value)} placeholder="VIP, follow-up, billing" />
                        </label>
                        <div className="mt-2 flex flex-wrap gap-2">{(conversation.labels || []).map(label => <span key={label} className="rounded-full bg-blue-50 px-2.5 py-1 text-xs text-blue-800">{label}</span>)}</div>
                        <button disabled={labelsForm.processing} className="mt-3 rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Save labels</button>
                    </form>
                    {isAdmin && conversation.status === 'open' && <form onSubmit={assign} className="mt-5 flex flex-wrap items-end gap-2 border-t border-slate-100 pt-4">
                        <FormErrorSummary errors={assignment.errors} /><label className="min-w-64 flex-1 text-sm font-medium text-slate-700">Assign to workspace user<select className={field} value={assignment.data.assigned_user_id} onChange={event => assignment.setData('assigned_user_id', event.target.value)} required><option value="">Choose team member</option>{team_members.map(member => <option key={member.id} value={member.id}>{member.name} · {member.email}</option>)}</select></label><button disabled={assignment.processing} className="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-semibold text-slate-700">Assign</button></form>}
                </div>
                <section className="mt-6 rounded-xl border border-slate-200 bg-white p-5">
                    <div className="flex flex-wrap items-center justify-between gap-2"><h2 className="text-lg font-semibold text-slate-900">Message history</h2><span className="text-xs text-slate-500">Live refresh · 8 sec</span></div>
                    <div className="mt-4 space-y-3">
                        {messages.map(message => <div key={message.id} className={'max-w-3xl rounded-xl p-4 ' + (message.direction === 'outbound' ? 'ml-auto bg-blue-50' : 'bg-slate-100')}>
                            <div className="flex items-center justify-between gap-3 text-xs text-slate-500"><span>{message.direction === 'outbound' ? 'Business' : 'Customer'} · {message.message_type}</span><span>{deliveryLabels[message.delivery_status] || message.delivery_status}</span></div>
                            <p className="mt-2 whitespace-pre-wrap text-sm text-slate-800">{message.body || '[' + message.message_type + ' message]'}</p>
                            {message.manual_reconciliation && <div className="mt-3 rounded-lg border border-slate-200 bg-white p-3 text-xs text-slate-700">
                                <p className="font-semibold">Staff delivery review · {message.manual_reconciliation.outcome.replaceAll('_', ' ')}</p>
                                <p className="mt-1">{message.manual_reconciliation.reason}</p>
                                <p className="mt-1 text-slate-500">Reviewed {new Date(message.manual_reconciliation.reviewed_at).toLocaleString()} · Provider status at review: unknown · Current: {deliveryLabels[message.delivery_status] || message.delivery_status}</p>
                            </div>}
                            {message.delivery_status === 'unknown' && !message.manual_reconciliation && canReviewDelivery && <form onSubmit={event => {
                                event.preventDefault();
                                const form = new FormData(event.currentTarget);
                                router.post('/conversations/' + conversation.id + '/messages/' + message.id + '/delivery-review', {
                                    outcome: String(form.get('outcome') || ''),
                                    reason: String(form.get('reason') || ''),
                                });
                            }} className="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3">
                                <p className="text-sm font-semibold text-amber-900">Review unknown delivery</p>
                                <p className="mt-1 text-xs text-amber-800">Record what the customer confirmed. This does not change Meta's delivery status and will not resend the message.</p>
                                <select name="outcome" required className="mt-2 w-full rounded-lg border border-amber-300 bg-white px-3 py-2 text-sm text-slate-900">
                                    <option value="customer_confirmed_received">Customer confirmed received</option>
                                    <option value="customer_confirmed_not_received">Customer confirmed not received</option>
                                    <option value="unable_to_confirm">Unable to confirm</option>
                                </select>
                                <textarea name="reason" required minLength={10} maxLength={500} rows={2} className="mt-2 w-full rounded-lg border border-amber-300 bg-white px-3 py-2 text-sm text-slate-900" placeholder="Record how this was confirmed (10–500 characters)." />
                                <button className="mt-2 rounded-lg bg-amber-800 px-3 py-2 text-xs font-semibold text-white">Save delivery review</button>
                            </form>}
                            {message.media_url && (message.message_type === 'image' || message.message_type === 'sticker') && <img src={message.media_url} alt={message.body || 'WhatsApp image attachment'} loading="lazy" className="mt-3 max-h-96 max-w-full rounded-lg object-contain" />}
                            {message.media_url && message.message_type === 'video' && <video src={message.media_url} controls preload="metadata" className="mt-3 max-h-96 max-w-full rounded-lg" />}
                            {message.media_url && message.message_type === 'audio' && <audio src={message.media_url} controls preload="none" className="mt-3 w-full" />}
                            {message.media_url && message.message_type === 'document' && <a href={message.media_url} target="_blank" rel="noopener noreferrer" className="mt-3 inline-block text-sm font-semibold text-blue-700 underline">Open attached document</a>}
                            {message.sent_at && <p className="mt-2 text-right text-xs text-slate-400">{new Date(message.sent_at).toLocaleString()}</p>}
                        </div>)}
                        {messages.length === 0 && <p className="text-sm text-slate-500">No messages yet.</p>}
                    </div>
                </section>
                {humanActive && conversation.status === 'open' && <div className="mt-6 grid gap-6 md:grid-cols-2">
                    <form onSubmit={submitReply} className="rounded-xl border border-slate-200 bg-white p-5">
                        <FormErrorSummary errors={reply.errors} />
                        <h2 className="font-semibold text-slate-900">Reply to customer</h2>
                        <textarea className={field} rows={4} maxLength={4096} value={reply.data.body} onChange={event => reply.setData('body', event.target.value)} placeholder="Write a WhatsApp reply..." required />
                        {reply.errors.body && <p className="mt-1 text-sm text-red-600">{reply.errors.body}</p>}
                        <button disabled={reply.processing} className="mt-3 rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white">Send reply</button>
                    </form>
                    <form onSubmit={submitNote} className="rounded-xl border border-slate-200 bg-white p-5">
                        <FormErrorSummary errors={note.errors} />
                        <h2 className="font-semibold text-slate-900">Internal note</h2>
                        <textarea className={field} rows={4} maxLength={5000} value={note.data.body} onChange={event => note.setData('body', event.target.value)} placeholder="Private note for your team..." required />
                        {note.errors.body && <p className="mt-1 text-sm text-red-600">{note.errors.body}</p>}
                        <button disabled={note.processing} className="mt-3 rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Save note</button>
                    </form>
                </div>}
                <section className="mt-6 rounded-xl border border-slate-200 bg-white p-5">
                    <h2 className="text-lg font-semibold text-slate-900">Internal notes</h2>
                    {notes.length === 0 ? <p className="mt-3 text-sm text-slate-500">No internal notes.</p> : <ul className="mt-3 space-y-3">{notes.map(item => <li key={item.id} className="rounded-lg bg-yellow-50 p-4"><p className="whitespace-pre-wrap text-sm text-slate-800">{item.body}</p><p className="mt-2 text-xs text-slate-500">{item.author}{item.created_at ? ' · ' + new Date(item.created_at).toLocaleString() : ''}</p></li>)}</ul>}
                </section>
            </div>
        </main>
    );
}
