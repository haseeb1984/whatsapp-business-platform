import { Head, usePage } from '@inertiajs/react';

type Package = { id: string; name: string; description: string | null; price: string; currency: string; features: string[] };
type Props = { packages: Package[] };

export default function OnboardingPricing() {
    const { packages } = usePage<Props>().props;
    return <main className="min-h-screen bg-slate-50 px-5 py-12 text-slate-900 sm:px-8">
        <Head title="One-Time Onboarding & Setup Fee" />
        <div className="mx-auto max-w-6xl">
            <p className="text-sm font-semibold uppercase tracking-wider text-blue-700">Junction WA</p>
            <h1 className="mt-3 text-3xl font-bold sm:text-4xl">One-Time Onboarding & Setup Fee</h1>
            <p className="mt-3 max-w-3xl text-slate-600">Choose assisted setup if you want Junction Systems to configure your workspace and integrations. Self-service registration and setup remain free.</p>
            <div className="mt-8 grid gap-5 md:grid-cols-3">
                {packages.map(item => <article key={item.id} className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <h2 className="text-xl font-bold">{item.name}</h2>
                    <p className="mt-2 text-sm text-slate-600">{item.description}</p>
                    <p className="mt-5 text-3xl font-bold">{item.currency} {Number(item.price).toLocaleString()}</p>
                    <p className="text-xs text-slate-500">One-time fee · not recurring</p>
                    <ul className="mt-5 space-y-2 text-sm">{item.features.map((feature, index) => <li key={index} className="flex gap-2"><span aria-hidden="true">✓</span><span>{feature}</span></li>)}</ul>
                    <div className="mt-6 flex flex-wrap gap-2"><a href="/register" className="inline-flex rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800">Create free account</a><a href="/assisted-onboarding" className="inline-flex rounded-lg border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-800 hover:bg-blue-50">Request assisted setup</a></div>
                </article>)}
            </div>
            <p className="mt-8 text-sm text-slate-500">These fees cover assisted onboarding only. Groq, email, Google, WhatsApp/Meta and other third-party usage charges remain payable directly by your business to those providers. Package selection does not trigger a payment or activate a paid service.</p>
        </div>
    </main>;
}
