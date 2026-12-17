import FormErrorSummary from '../../../Components/FormErrorSummary';
import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent, ReactNode } from 'react';

type Profile = {
    display_name: string;
    description: string | null;
    email: string | null;
    phone: string | null;
    website: string | null;
    address: string | null;
    timezone: string;
    locale: string;
};
type DeliveryZone = { name: string; match_terms: string; fee_amount: string; minimum_order_amount: string; active: boolean };
type RetentionPolicy = { messages_days: number; webhook_payload_days: number; audit_days: number };
type Props = { profile: Profile | null; timezones: string[]; businessType: string; deliveryZones: { name: string; match_terms: string[]; fee_amount: string; minimum_order_amount: string; active: boolean }[]; retentionPolicy: RetentionPolicy };

export default function EditBusinessProfile() {
    const { profile, timezones, businessType, deliveryZones, retentionPolicy } = usePage<Props>().props;
    const { data, setData, put, transform, processing, errors } = useForm({
        business_type: businessType ?? 'professional_services',
        display_name: profile?.display_name ?? '',
        description: profile?.description ?? '',
        email: profile?.email ?? '',
        phone: profile?.phone ?? '',
        website: profile?.website ?? '',
        address: profile?.address ?? '',
        timezone: profile?.timezone ?? 'UTC',
        locale: profile?.locale ?? 'en',
        delivery_zones: (deliveryZones ?? []).map(zone => ({ ...zone, match_terms: zone.match_terms.join(', ') })),
        retention_policy: retentionPolicy ?? { messages_days: 365, webhook_payload_days: 30, audit_days: 2555 },
    });

    function submit(event: FormEvent) {
        event.preventDefault();
        transform(form => ({ ...form, delivery_zones: form.delivery_zones.map(zone => ({ ...zone, match_terms: zone.match_terms.split(',').map(term => term.trim()).filter(Boolean) })) })).put('/business/profile');
    }

    const fieldClass = 'mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-slate-900 shadow-sm focus:border-blue-500 focus:outline-none';
    return (
        <main className="min-h-screen bg-slate-50 px-6 py-10">
            <Head title="Business profile" />
            <div className="mx-auto max-w-3xl">
                <a href="/dashboard" className="text-sm text-blue-700 hover:underline">← Dashboard</a>
                <h1 className="mt-4 text-3xl font-bold text-slate-900">Business profile</h1>
                <p className="mt-2 text-slate-600">Configure the business identity and regional settings used by the virtual receptionist.</p>
                {businessType === 'clinic' && <p role="status" className="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">Clinic / Healthcare onboarding is paused. Existing clinic workspaces remain restricted until privacy, retention and clinical-safety review is completed.</p>}
                <form onSubmit={submit} className="mt-8 space-y-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <FormErrorSummary errors={errors} />
                    <Field label="Business type" error={errors.business_type}><select className={fieldClass} value={data.business_type} onChange={e => setData('business_type', e.target.value)}><option value="retail">Retail / E-commerce</option><option value="salon_beauty">Salon / Beauty</option><option value="restaurant">Restaurant / Food</option><option value="professional_services">Professional services</option>{businessType === 'clinic' && <option value="clinic" disabled>Clinic / Healthcare (restricted)</option>}</select></Field>
                    <Field label="Business display name" error={errors.display_name}><input className={fieldClass} value={data.display_name} onChange={e => setData('display_name', e.target.value)} required maxLength={160} /></Field>
                    <Field label="Description" error={errors.description}><textarea className={fieldClass} rows={4} value={data.description} onChange={e => setData('description', e.target.value)} maxLength={5000} /></Field>
                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field label="Contact email" error={errors.email}><input type="email" className={fieldClass} value={data.email} onChange={e => setData('email', e.target.value)} /></Field>
                        <Field label="Phone" error={errors.phone}><input className={fieldClass} value={data.phone} onChange={e => setData('phone', e.target.value)} maxLength={32} /></Field>
                        <Field label="Website" error={errors.website}><input type="url" className={fieldClass} value={data.website} onChange={e => setData('website', e.target.value)} placeholder="https://" /></Field>
                        <Field label="Locale" error={errors.locale}><input className={fieldClass} value={data.locale} onChange={e => setData('locale', e.target.value)} placeholder="en or en-US" /></Field>
                    </div>
                    <Field label="Address" error={errors.address}><textarea className={fieldClass} rows={3} value={data.address} onChange={e => setData('address', e.target.value)} maxLength={2000} /></Field>
                    <Field label="Business timezone" error={errors.timezone}>
                        <select className={fieldClass} value={data.timezone} onChange={e => setData('timezone', e.target.value)}>
                            {timezones.map(timezone => <option key={timezone} value={timezone}>{timezone}</option>)}
                        </select>
                    </Field>
                    {(data.business_type === 'retail' || data.business_type === 'restaurant') && <fieldset className="space-y-4 rounded-xl border border-slate-200 p-4"><legend className="px-1 font-semibold text-slate-900">Delivery areas and fees</legend><p className="text-sm text-slate-600">Add area names or address keywords separated by commas. An address must match an active area before the system quotes its fee. If no areas are configured, delivery remains subject to manual business confirmation.</p>
                        {data.delivery_zones.map((zone, index) => <div key={index} className="space-y-3 rounded-lg bg-slate-50 p-4">
                            <div className="grid gap-3 sm:grid-cols-2"><Field label="Zone name"><input className={fieldClass} value={zone.name} maxLength={120} onChange={e => setData('delivery_zones', data.delivery_zones.map((z,i) => i===index ? {...z,name:e.target.value} : z))} /></Field><Field label="Address match terms"><input className={fieldClass} value={zone.match_terms} placeholder="e.g. North Nazimabad, Buffer Zone" onChange={e => setData('delivery_zones', data.delivery_zones.map((z,i) => i===index ? {...z,match_terms:e.target.value} : z))} /><span className="text-xs font-normal text-slate-500">Comma-separated; use distinct, recognizable area names.</span></Field>
                            <Field label="Delivery fee"><input type="number" min="0" step="0.01" className={fieldClass} value={zone.fee_amount} onChange={e => setData('delivery_zones', data.delivery_zones.map((z,i) => i===index ? {...z,fee_amount:e.target.value} : z))} /></Field><Field label="Minimum order"><input type="number" min="0" step="0.01" className={fieldClass} value={zone.minimum_order_amount} onChange={e => setData('delivery_zones', data.delivery_zones.map((z,i) => i===index ? {...z,minimum_order_amount:e.target.value} : z))} /></Field></div>
                            <div className="flex items-center justify-between"><label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={zone.active} onChange={e => setData('delivery_zones', data.delivery_zones.map((z,i) => i===index ? {...z,active:e.target.checked} : z))} /> Active</label><button type="button" className="rounded-lg border border-red-200 px-3 py-2 text-sm text-red-700" onClick={() => setData('delivery_zones', data.delivery_zones.filter((_,i) => i!==index))}>Remove zone</button></div>
                        </div>)}
                        {data.delivery_zones.length < 30 && <button type="button" className="rounded-lg border px-3 py-2 text-sm" onClick={() => setData('delivery_zones', [...data.delivery_zones, {name:'',match_terms:'',fee_amount:'0.00',minimum_order_amount:'0.00',active:true}])}>Add delivery zone</button>}
                        {(errors as Record<string, string>)['delivery_zones'] && <p className="text-sm text-red-600">{(errors as Record<string, string>)['delivery_zones']}</p>}
                    </fieldset>}
                    <fieldset className="space-y-4 rounded-xl border border-slate-200 p-4">
                        <legend className="px-1 font-semibold text-slate-900">Data retention</legend>
                        <p className="text-sm text-slate-600">Choose how long this workspace retains customer messages, raw webhook payloads and audit history. Platform safeguards enforce the allowed ranges. Financial, order and appointment records are governed separately and are not automatically removed by message retention.</p>
                        <div className="grid gap-4 sm:grid-cols-3">
                            <Field label="Customer messages (days)" error={(errors as Record<string, string>)['retention_policy.messages_days']}><input type="number" min="30" max="2555" className={fieldClass} value={data.retention_policy.messages_days} onChange={e => setData('retention_policy', {...data.retention_policy, messages_days: Number(e.target.value)})} /></Field>
                            <Field label="Raw webhook payloads (days)" error={(errors as Record<string, string>)['retention_policy.webhook_payload_days']}><input type="number" min="7" max="90" className={fieldClass} value={data.retention_policy.webhook_payload_days} onChange={e => setData('retention_policy', {...data.retention_policy, webhook_payload_days: Number(e.target.value)})} /></Field>
                            <Field label="Audit history (days)" error={(errors as Record<string, string>)['retention_policy.audit_days']}><input type="number" min="365" max="3650" className={fieldClass} value={data.retention_policy.audit_days} onChange={e => setData('retention_policy', {...data.retention_policy, audit_days: Number(e.target.value)})} /></Field>
                        </div>
                        <p className="text-xs text-slate-500">Defaults: 365 days, 30 days and 2,555 days (7 years). Saving preferences does not immediately delete existing data.</p>
                        <div className="flex flex-wrap gap-3 text-sm"><a className="font-medium text-blue-700 hover:underline" href="/business/data-export?format=json">Export workspace data (JSON)</a><a className="font-medium text-blue-700 hover:underline" href="/business/data-export?format=csv">Export workspace data (CSV)</a><a className="text-sm font-medium text-blue-700 hover:underline" href="/business/data-governance">Manage legal holds</a>
                    </div>
                    </fieldset>
                    <div className="flex items-center justify-between border-t border-slate-100 pt-5">
                        <p className="text-xs text-slate-500">Saved separately for each business workspace.</p>
                        <button disabled={processing} className="rounded-lg bg-blue-700 px-5 py-2.5 font-semibold text-white disabled:opacity-50">{processing ? 'Saving…' : 'Save profile'}</button>
                    </div>
                </form>
            </div>
        </main>
    );
}

function Field({ label, error, children }: { label: string; error?: string; children: ReactNode }) {
    return <label className="block text-sm font-medium text-slate-700">{label}{children}{error && <span className="mt-1 block text-sm text-red-600">{error}</span>}</label>;
}
