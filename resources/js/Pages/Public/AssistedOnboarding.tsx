import { Head, useForm, usePage } from '@inertiajs/react';

type Feature = { label: string; group: string };
type Package = { id: string; name: string; price: string; currency: string; description: string | null; features: string[]; feature_scope: Record<string, boolean> | null; feature_entitlements: Record<string, boolean> | null };
type Props = { packages: Package[]; featureCatalogue: Record<string, Feature>; productFeatureCatalogue: Record<string, Feature> };

export default function AssistedOnboarding() {
    const { packages, featureCatalogue, productFeatureCatalogue } = usePage<Props>().props;
    const selectedPackage = packages.find(item => item.id === form.data.package_id);
    const form = useForm({ package_id: packages[0]?.id || '', contact_name: '', business_name: '', email: '', phone: '', business_type: 'other', requirements: '', consent_to_contact: false });
    function submit(e: React.FormEvent) { e.preventDefault(); form.post('/assisted-onboarding'); }
    return <main className="min-h-screen bg-slate-50 px-5 py-10 text-slate-900"><Head title="Request assisted onboarding" /><div className="mx-auto max-w-2xl">
        <a href="/onboarding-pricing" className="text-sm text-blue-700 hover:underline">← Setup packages</a>
        <h1 className="mt-4 text-3xl font-bold">Request assisted onboarding</h1>
        <p className="mt-2 text-sm text-slate-600">Self-service setup is free. This request is only an enquiry; no payment is collected and no paid third-party service is activated.</p>
        <form onSubmit={submit} className="mt-6 space-y-4 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <label className="block text-sm font-medium">Setup package<select required value={form.data.package_id} onChange={e => form.setData('package_id', e.target.value)} className="mt-1 w-full rounded-lg border p-3">{packages.map(p => <option key={p.id} value={p.id}>{p.name} — {p.currency} {Number(p.price).toLocaleString()} (one-time)</option>)}</select></label>
            {selectedPackage && <div className="rounded-lg bg-slate-50 p-4"><p className="font-semibold">{selectedPackage.name} · {selectedPackage.currency} {Number(selectedPackage.price).toLocaleString()} one-time</p>{selectedPackage.description && <p className="mt-1 text-sm text-slate-600">{selectedPackage.description}</p>}{Object.entries(selectedPackage.feature_scope || {}).some(([, enabled]) => enabled) && <div className="mt-3"><p className="text-xs font-semibold">Included setup tasks</p><ul className="mt-1 list-disc pl-5 text-sm text-slate-600">{Object.entries(selectedPackage.feature_scope || {}).filter(([, enabled]) => enabled).map(([key]) => <li key={key}>{featureCatalogue[key]?.label ?? key}</li>)}</ul></div>}{Object.entries(selectedPackage.feature_entitlements || {}).some(([, enabled]) => enabled) && <div className="mt-3"><p className="text-xs font-semibold">Product feature setup scope</p><ul className="mt-1 list-disc pl-5 text-sm text-slate-600">{Object.entries(selectedPackage.feature_entitlements || {}).filter(([, enabled]) => enabled).map(([key]) => <li key={key}>{productFeatureCatalogue[key]?.label ?? key}</li>)}</ul><p className="mt-2 text-xs text-slate-500">One-time setup scope; it does not activate recurring subscription access.</p></div>}{selectedPackage.features.length > 0 && <ul className="mt-3 list-disc pl-5 text-sm text-slate-600">{selectedPackage.features.map((feature,index)=><li key={index}>{feature}</li>)}</ul>}</div>}
            {([['contact_name','Your name'],['business_name','Business name'],['email','Email address'],['phone','Phone / WhatsApp']] as const).map(([key,label]) => <label key={key} className="block text-sm font-medium">{label}<input required type={key === 'email' ? 'email' : 'text'} value={form.data[key]} onChange={e => form.setData(key,e.target.value)} className="mt-1 w-full rounded-lg border p-3" /></label>)}
            <label className="block text-sm font-medium">Business type<select value={form.data.business_type} onChange={e => form.setData('business_type',e.target.value)} className="mt-1 w-full rounded-lg border p-3"><option value="retail">Retail / e-commerce</option><option value="salon_beauty">Salon / beauty</option><option value="restaurant">Restaurant</option><option value="professional_services">Professional services</option><option value="other">Other</option></select></label>
            <label className="block text-sm font-medium">What help do you need?<textarea rows={4} maxLength={3000} value={form.data.requirements} onChange={e => form.setData('requirements',e.target.value)} className="mt-1 w-full rounded-lg border p-3" /></label>
            <label className="flex items-start gap-2 text-sm"><input type="checkbox" checked={form.data.consent_to_contact} onChange={e => form.setData('consent_to_contact',e.target.checked)} /><span>I agree that Junction Systems may contact me about this setup request.</span></label>
            {Object.values(form.errors).length > 0 && <p role="alert" className="text-sm text-red-700">{Object.values(form.errors).join(' ')}</p>}
            <button disabled={form.processing || !form.data.consent_to_contact || packages.length === 0} className="rounded-lg bg-blue-700 px-5 py-3 font-semibold text-white disabled:opacity-50">Submit request</button>
        </form>
    </div></main>;
}
