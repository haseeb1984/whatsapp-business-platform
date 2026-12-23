import { Head, useForm, usePage } from '@inertiajs/react';

type Plan = { id: string; name: string; slug: string; description: string | null; currency: string; monthly_price: string | null; yearly_price: string | null; features: string[]; feature_entitlements: Record<string, boolean>; limits: Record<string, unknown>; is_active: boolean; is_public: boolean; is_contact_sales: boolean; sort_order: number };
type Props = { plans: Plan[]; featureCatalogue: Record<string, { label: string; group: string }> };

function PlanEditor({ plan, featureCatalogue }: { plan: Plan; featureCatalogue: Props['featureCatalogue'] }) {
    const form = useForm({
        name: plan.name, description: plan.description || '', currency: plan.currency,
        monthly_price: plan.monthly_price || '', yearly_price: plan.yearly_price || '',
        features: plan.features.join('\n'), feature_entitlements: Object.fromEntries(Object.keys(featureCatalogue).map(key => [key, plan.feature_entitlements?.[key] === true])), limits: JSON.stringify(plan.limits || {}, null, 2),
        is_active: plan.is_active, is_public: plan.is_public, is_contact_sales: plan.is_contact_sales, sort_order: plan.sort_order,
    });
    function save(event: React.FormEvent) {
        event.preventDefault();
        let limits: Record<string, unknown>;
        try { limits = JSON.parse(form.data.limits); } catch { form.setError('limits', 'Limits must be valid JSON.'); return; }
        form.transform(data => ({ ...data, monthly_price: data.monthly_price === '' ? null : data.monthly_price, yearly_price: data.yearly_price === '' ? null : data.yearly_price, features: data.features.split('\n').map(x => x.trim()).filter(Boolean), feature_entitlements: data.feature_entitlements, limits }))
            .put('/platform/subscription-plans/' + plan.id);
    }
    return <form onSubmit={save} className="rounded-xl border border-slate-700 bg-slate-900 p-5">
        <div className="flex flex-wrap items-center justify-between gap-2"><h2 className="text-lg font-semibold">{plan.name}</h2><span className="text-xs text-slate-400">{plan.slug}</span></div>
        <div className="mt-4 grid gap-3 sm:grid-cols-2">
            <label className="text-sm">Plan name<input value={form.data.name} onChange={e => form.setData('name', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <label className="text-sm">Currency<input maxLength={3} value={form.data.currency} onChange={e => form.setData('currency', e.target.value.toUpperCase())} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <label className="text-sm">Monthly price<input type="number" min="0" step="0.01" value={form.data.monthly_price} onChange={e => form.setData('monthly_price', e.target.value)} placeholder="Leave blank if unavailable" className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <label className="text-sm">Yearly price<input type="number" min="0" step="0.01" value={form.data.yearly_price} onChange={e => form.setData('yearly_price', e.target.value)} placeholder="Leave blank if unavailable" className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <label className="text-sm sm:col-span-2">Description<textarea rows={2} value={form.data.description} onChange={e => form.setData('description', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <label className="text-sm sm:col-span-2">Features (one per line)<textarea rows={5} value={form.data.features} onChange={e => form.setData('features', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <fieldset className="text-sm sm:col-span-2"><legend className="mb-2 font-semibold">Included product features</legend><div className="grid gap-2 sm:grid-cols-2">{Object.entries(featureCatalogue).map(([key, item]) => <label key={key} className="flex items-start gap-2 rounded-lg border border-slate-700 p-2"><input type="checkbox" checked={form.data.feature_entitlements[key] === true} onChange={e => form.setData('feature_entitlements', { ...form.data.feature_entitlements, [key]: e.target.checked })} /><span><span className="block">{item.label}</span><span className="text-xs text-slate-500">{item.group} · {key}</span></span></label>)}</div></fieldset>
            <label className="text-sm sm:col-span-2">Plan limits (JSON)<textarea rows={4} value={form.data.limits} onChange={e => form.setData('limits', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2 font-mono text-xs" /></label>
            <p className="text-xs text-slate-400 sm:col-span-2">Supported keys: ai_requests_per_day, ai_tokens_per_day, whatsapp_connections, whatsapp_messages_per_month and team_members, appointments_per_month. A positive value sets the cap; omitted or 0 means unlimited. Monthly WhatsApp quota counts outbound pending/sending/sent/unknown messages; inbound and failed messages do not count. Team seats count active user memberships plus unexpired pending invitations; staff scheduling profiles do not consume seats. Appointment quota counts active holds and confirmed/calendar-pending bookings created during the business-local calendar month; failed, expired and cancelled bookings are excluded.</p>
        </div>
        <div className="mt-4 flex flex-wrap gap-5 text-sm">
            <label className="flex items-center gap-2"><input type="checkbox" checked={form.data.is_active} onChange={e => form.setData('is_active', e.target.checked)} /> Active</label>
            <label className="flex items-center gap-2"><input type="checkbox" checked={form.data.is_public} onChange={e => form.setData('is_public', e.target.checked)} /> Show publicly</label>
            <label className="flex items-center gap-2"><input type="checkbox" checked={form.data.is_contact_sales} onChange={e => form.setData('is_contact_sales', e.target.checked)} /> Contact sales</label>
        </div>
        <div className="mt-4 flex items-center justify-between gap-3"><label className="text-sm">Order<input type="number" min="0" value={form.data.sort_order} onChange={e => form.setData('sort_order', Number(e.target.value))} className="ml-2 w-20 rounded border border-slate-600 bg-slate-950 px-2 py-1" /></label><button disabled={form.processing} className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Save plan</button></div>
        {Object.values(form.errors).length > 0 && <p className="mt-2 text-sm text-red-300">{Object.values(form.errors).join(' ')}</p>}
    </form>;
}

export default function SubscriptionPlans() {
    const { plans, featureCatalogue } = usePage<Props>().props;
    const defaultEntitlements = Object.fromEntries(Object.keys(featureCatalogue).map(key => [key, false]));
    const create = useForm({ name: '', description: '', currency: 'PKR', monthly_price: '', yearly_price: '', features: '', feature_entitlements: defaultEntitlements, limits: '{}', is_active: true, is_public: true, is_contact_sales: false, sort_order: plans.length });
    function createPlan(event: React.FormEvent) {
        event.preventDefault();
        let limits: Record<string, unknown>;
        try { limits = JSON.parse(create.data.limits); } catch { create.setError('limits', 'Limits must be valid JSON.'); return; }
        create.transform(data => ({ ...data, monthly_price: data.monthly_price === '' ? null : data.monthly_price, yearly_price: data.yearly_price === '' ? null : data.yearly_price, features: data.features.split('\n').map(x => x.trim()).filter(Boolean), feature_entitlements: data.feature_entitlements, limits }))
            .post('/platform/subscription-plans', { onSuccess: () => create.reset('name', 'description', 'monthly_price', 'yearly_price', 'features') });
    }
    return <main className="min-h-screen bg-slate-950 px-5 py-8 text-slate-100 sm:px-8"><Head title="Subscription plans" /><div className="mx-auto max-w-5xl">
        <a href="/platform" className="text-sm text-emerald-300 hover:underline">← Platform operations</a>
        <h1 className="mt-4 text-3xl font-bold">Product subscription plans</h1>
        <p className="mt-2 text-sm text-slate-400">Configure public plan prices, features and usage limits. This is separate from one-time assisted onboarding fees. Price changes do not reprice existing subscriptions or invoices.</p>
        <p className="mt-2 text-xs text-slate-500">Supported limits: <code>ai_requests_per_day</code> and <code>ai_tokens_per_day</code> set daily AI ceilings; <code>whatsapp_connections</code> limits saved WhatsApp connections; <code>whatsapp_messages_per_month</code> limits outbound WhatsApp messages per calendar month in the business timezone; <code>team_members</code> limits active memberships plus pending invitations; <code>appointments_per_month</code> limits active holds and confirmed/calendar-pending bookings created during the business-local calendar month. Use a positive integer for a ceiling; omit the key or use 0 for unlimited. The platform AI safety cap, when configured, remains the stricter limit. Existing subscriptions retain their saved plan-limit snapshot.</p>
        <form onSubmit={createPlan} className="mt-6 rounded-xl border border-emerald-800 bg-slate-900 p-5">
            <h2 className="text-lg font-semibold">Create a subscription plan</h2>
            <div className="mt-4 grid gap-3 sm:grid-cols-2">
                <label className="text-sm">Plan name<input required value={create.data.name} onChange={e => create.setData('name', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
                <label className="text-sm">Currency<input required maxLength={3} value={create.data.currency} onChange={e => create.setData('currency', e.target.value.toUpperCase())} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
                <label className="text-sm">Monthly price<input type="number" min="0" step="0.01" value={create.data.monthly_price} onChange={e => create.setData('monthly_price', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
                <label className="text-sm">Yearly price<input type="number" min="0" step="0.01" value={create.data.yearly_price} onChange={e => create.setData('yearly_price', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
                <label className="text-sm sm:col-span-2">Description<textarea rows={2} value={create.data.description} onChange={e => create.setData('description', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
                <label className="text-sm sm:col-span-2">Features (one per line)<textarea rows={4} value={create.data.features} onChange={e => create.setData('features', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
                <fieldset className="text-sm sm:col-span-2"><legend className="mb-2 font-semibold">Included product features</legend><div className="grid gap-2 sm:grid-cols-2">{Object.entries(featureCatalogue).map(([key, item]) => <label key={key} className="flex items-start gap-2 rounded-lg border border-slate-700 p-2"><input type="checkbox" checked={create.data.feature_entitlements[key] === true} onChange={e => create.setData('feature_entitlements', { ...create.data.feature_entitlements, [key]: e.target.checked })} /><span><span className="block">{item.label}</span><span className="text-xs text-slate-500">{item.group} · {key}</span></span></label>)}</div></fieldset>
                <label className="text-sm sm:col-span-2">Limits (JSON)<textarea rows={3} value={create.data.limits} onChange={e => create.setData('limits', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2 font-mono text-xs" /></label>
                <p className="text-xs text-slate-400 sm:col-span-2">Supported keys: ai_requests_per_day, ai_tokens_per_day, whatsapp_connections, whatsapp_messages_per_month, team_members and appointments_per_month. A positive value sets the cap; omitted or 0 means unlimited. Monthly WhatsApp quota counts outbound pending/sending/sent/unknown messages; inbound and failed messages do not count. Team seats count active user memberships plus unexpired pending invitations; staff scheduling profiles do not consume seats.</p>
            </div>
            <div className="mt-4 flex flex-wrap gap-5 text-sm">
                <label className="flex items-center gap-2"><input type="checkbox" checked={create.data.is_active} onChange={e => create.setData('is_active', e.target.checked)} /> Active</label>
                <label className="flex items-center gap-2"><input type="checkbox" checked={create.data.is_public} onChange={e => create.setData('is_public', e.target.checked)} /> Public</label>
                <label className="flex items-center gap-2"><input type="checkbox" checked={create.data.is_contact_sales} onChange={e => create.setData('is_contact_sales', e.target.checked)} /> Contact sales</label>
            </div>
            <button disabled={create.processing} className="mt-4 rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Create plan</button>
            {Object.values(create.errors).length > 0 && <p className="mt-2 text-sm text-red-300">{Object.values(create.errors).join(' ')}</p>}
        </form>
        <div className="mt-8 space-y-4">{plans.map(plan => <PlanEditor key={plan.id} plan={plan} featureCatalogue={featureCatalogue} />)}</div>
    </div></main>;
}
