import { Head, useForm, usePage } from '@inertiajs/react';

type Package = { id: string; name: string; slug: string; description: string | null; price: string; currency: string; features: string[]; feature_scope: Record<string, boolean>; feature_entitlements: Record<string, boolean>; is_active: boolean; sort_order: number };
type Feature = { label: string; group: string };
type Props = { packages: Package[]; featureCatalogue: Record<string, Feature>; productFeatureCatalogue: Record<string, Feature> };

function PackageEditor({ item, featureCatalogue, productFeatureCatalogue }: { item: Package; featureCatalogue: Props['featureCatalogue']; productFeatureCatalogue: Props['productFeatureCatalogue'] }) {
    const form = useForm({
        name: item.name, description: item.description || '', price: item.price,
        currency: item.currency, features: item.features.join('\n'), feature_scope: item.feature_scope || {}, feature_entitlements: item.feature_entitlements || {},
        is_active: item.is_active, sort_order: item.sort_order,
    });
    function save(event: React.FormEvent) {
        event.preventDefault();
        form.transform(data => ({ ...data, features: data.features.split('\n').map(x => x.trim()).filter(Boolean), feature_scope: data.feature_scope }))
            .put('/platform/onboarding-packages/' + item.id);
    }
    return (
        <form onSubmit={save} className="rounded-xl border border-slate-700 bg-slate-900 p-5">
            <div className="flex items-center justify-between gap-3"><h2 className="text-lg font-semibold">{item.name} <span className="text-xs text-slate-500">({item.slug})</span></h2><span className="text-xs text-slate-400">One-time fee</span></div>
            <div className="mt-4 grid gap-3 sm:grid-cols-2">
                <label className="text-sm">Package name<input value={form.data.name} onChange={e => form.setData('name', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
                <label className="text-sm">Price<input type="number" min="0" step="0.01" value={form.data.price} onChange={e => form.setData('price', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
                <label className="text-sm">Currency (ISO 3-letter)<input maxLength={3} value={form.data.currency} onChange={e => form.setData('currency', e.target.value.toUpperCase())} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
                <label className="text-sm">Display order<input type="number" min="0" value={form.data.sort_order} onChange={e => form.setData('sort_order', Number(e.target.value))} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
                <label className="text-sm sm:col-span-2">Description<textarea rows={2} value={form.data.description} onChange={e => form.setData('description', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
                <label className="text-sm sm:col-span-2">Features (one per line)<textarea rows={5} value={form.data.features} onChange={e => form.setData('features', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            </div>
            <fieldset className="mt-4 text-sm"><legend className="mb-2 font-semibold">Included assisted-setup tasks (one-time service scope)</legend><div className="grid gap-2 sm:grid-cols-2">{Object.entries(featureCatalogue).map(([key, item]) => <label key={key} className="flex items-start gap-2 rounded-lg border border-slate-700 p-2"><input type="checkbox" checked={form.data.feature_scope[key] === true} onChange={e => form.setData('feature_scope', { ...form.data.feature_scope, [key]: e.target.checked })} /><span><span className="block">{item.label}</span><span className="text-xs text-slate-500">{item.group} · {key}</span></span></label>)}</div></fieldset>
            <fieldset className="mt-4 text-sm"><legend className="mb-2 font-semibold">Product features associated with this setup package</legend><p className="mb-2 text-xs text-slate-400">These are package-level selections for the one-time setup offer. They do not grant or change recurring subscription access.</p><div className="grid gap-2 sm:grid-cols-2">{Object.entries(productFeatureCatalogue).map(([key, feature]) => <label key={key} className="flex items-start gap-2 rounded-lg border border-slate-700 p-2"><input type="checkbox" checked={form.data.feature_entitlements[key] === true} onChange={e => form.setData('feature_entitlements', { ...form.data.feature_entitlements, [key]: e.target.checked })} /><span><span className="block">{feature.label}</span><span className="text-xs text-slate-500">{feature.group} · {key}</span></span></label>)}</div></fieldset>
            <label className="mt-4 flex items-center gap-2 text-sm"><input type="checkbox" checked={form.data.is_active} onChange={e => form.setData('is_active', e.target.checked)} /> Visible and available</label>
            <div className="mt-4 flex items-center justify-between"><p className="text-xs text-slate-500">Changes affect new customers only, not existing subscriptions or prior invoices.</p><button disabled={form.processing} className="rounded-lg bg-violet-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Save package</button></div>
            {Object.values(form.errors).length > 0 && <p className="mt-2 text-sm text-red-300">{Object.values(form.errors).join(' ')}</p>}
        </form>
    );
}

function NewPackageEditor({ featureCatalogue, productFeatureCatalogue, nextOrder }: { featureCatalogue: Props['featureCatalogue']; productFeatureCatalogue: Props['productFeatureCatalogue']; nextOrder: number }) {
    const form = useForm({
        name: '', description: '', price: '', currency: 'PKR', features: '',
        feature_scope: Object.fromEntries(Object.keys(featureCatalogue).map(key => [key, false])),
        feature_entitlements: Object.fromEntries(Object.keys(productFeatureCatalogue).map(key => [key, false])),
        is_active: true, sort_order: nextOrder,
    });
    function save(event: React.FormEvent) {
        event.preventDefault();
        form.transform(data => ({ ...data, features: data.features.split('\n').map(x => x.trim()).filter(Boolean) }))
            .post('/platform/onboarding-packages', { onSuccess: () => form.reset('name', 'description', 'price', 'features') });
    }
    return <form onSubmit={save} className="rounded-xl border border-emerald-800 bg-slate-900 p-5">
        <h2 className="text-lg font-semibold">Create an onboarding package</h2>
        <p className="mt-1 text-xs text-slate-400">Create another one-time setup tier. Its setup tasks and product-feature setup scope are independent of recurring subscription plans.</p>
        <div className="mt-4 grid gap-3 sm:grid-cols-2">
            <label className="text-sm">Package name<input required value={form.data.name} onChange={e => form.setData('name', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <label className="text-sm">One-time price<input required type="number" min="0" step="0.01" value={form.data.price} onChange={e => form.setData('price', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <label className="text-sm">Currency<input required maxLength={3} value={form.data.currency} onChange={e => form.setData('currency', e.target.value.toUpperCase())} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <label className="text-sm">Display order<input type="number" min="0" value={form.data.sort_order} onChange={e => form.setData('sort_order', Number(e.target.value))} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <label className="text-sm sm:col-span-2">Description<textarea rows={2} value={form.data.description} onChange={e => form.setData('description', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
            <label className="text-sm sm:col-span-2">Customer-facing features (one per line)<textarea required rows={3} value={form.data.features} onChange={e => form.setData('features', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-600 bg-slate-950 px-3 py-2" /></label>
        </div>
        <fieldset className="mt-4 text-sm"><legend className="mb-2 font-semibold">Included assisted-setup tasks</legend><div className="grid gap-2 sm:grid-cols-2">{Object.entries(featureCatalogue).map(([key, feature]) => <label key={key} className="flex items-start gap-2 rounded-lg border border-slate-700 p-2"><input type="checkbox" checked={form.data.feature_scope[key] === true} onChange={e => form.setData('feature_scope', { ...form.data.feature_scope, [key]: e.target.checked })} /><span>{feature.label}<span className="block text-xs text-slate-500">{key}</span></span></label>)}</div></fieldset>
        <fieldset className="mt-4 text-sm"><legend className="mb-2 font-semibold">Product features included in setup scope</legend><p className="mb-2 text-xs text-slate-400">These do not grant recurring access; subscription-plan entitlements remain separate.</p><div className="grid gap-2 sm:grid-cols-2">{Object.entries(productFeatureCatalogue).map(([key, feature]) => <label key={key} className="flex items-start gap-2 rounded-lg border border-slate-700 p-2"><input type="checkbox" checked={form.data.feature_entitlements[key] === true} onChange={e => form.setData('feature_entitlements', { ...form.data.feature_entitlements, [key]: e.target.checked })} /><span>{feature.label}<span className="block text-xs text-slate-500">{key}</span></span></label>)}</div></fieldset>
        <div className="mt-4 flex items-center justify-between"><label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={form.data.is_active} onChange={e => form.setData('is_active', e.target.checked)} /> Publish immediately</label><button disabled={form.processing} className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Create package</button></div>
        {Object.values(form.errors).length > 0 && <p className="mt-2 text-sm text-red-300">{Object.values(form.errors).join(' ')}</p>}
    </form>;
}

export default function OnboardingPackages() {
    const { packages, featureCatalogue, productFeatureCatalogue } = usePage<Props>().props;
    return <main className="min-h-screen bg-slate-950 px-5 py-8 text-slate-100 sm:px-8">
        <Head title="Onboarding packages" />
        <div className="mx-auto max-w-5xl">
            <a href="/platform" className="text-sm text-violet-300 hover:underline">← Platform operations</a>
            <h1 className="mt-4 text-3xl font-bold">One-Time Onboarding & Setup Fee</h1>
            <p className="mt-2 text-sm text-slate-400">Manage the assisted setup packages. Self-service setup remains free. These are one-time service fees, separate from recurring plans and third-party provider bills. No payment is collected from this screen.</p>
            <div className="mt-6"><NewPackageEditor featureCatalogue={featureCatalogue} productFeatureCatalogue={productFeatureCatalogue} nextOrder={packages.length ? Math.max(...packages.map(item => item.sort_order)) + 10 : 10} /></div><div className="mt-6 space-y-4">{packages.map(item => <PackageEditor key={item.id} item={item} featureCatalogue={featureCatalogue} productFeatureCatalogue={productFeatureCatalogue} />)}</div>
        </div>
    </main>;
}
