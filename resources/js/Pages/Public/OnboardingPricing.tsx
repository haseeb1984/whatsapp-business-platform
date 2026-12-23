import { Head, usePage } from '@inertiajs/react';
import Brand from '../../Components/Brand';

type Package = { id: string; name: string; description: string | null; price: string; currency: string; features: string[]; feature_scope: Record<string, boolean> | null; feature_entitlements: Record<string, boolean> | null };
type Feature = { label: string; group: string };
type Props = { packages: Package[]; featureCatalogue: Record<string, Feature>; productFeatureCatalogue: Record<string, Feature> };
type Props = { packages: Package[] };

const links = [
    ['Home', '/'],
    ['About', '/about'],
    ['Pricing', '/pricing'],
    ['Contact', '/contact'],
];

export default function OnboardingPricing() {
    const { packages, featureCatalogue, productFeatureCatalogue } = usePage<Props>().props;

    return (
        <>
            <Head title="Assisted Onboarding & Setup Packages">
                <meta name="description" content="Explore optional one-time Junction WA assisted onboarding packages. Self-service registration remains free." />
                <meta name="robots" content="index,follow" />
            </Head>
            <div className="min-h-screen bg-white text-slate-900">
                <a href="#main-content" className="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-white focus:px-4 focus:py-3 focus:text-emerald-800 focus:shadow-lg">Skip to content</a>

                <header className="border-b border-slate-200 bg-white">
                    <nav aria-label="Main navigation" className="mx-auto flex max-w-7xl items-center justify-between gap-6 px-5 py-4 sm:px-8">
                        <a href="/" className="rounded focus:outline-none focus:ring-2 focus:ring-emerald-600"><Brand /></a>
                        <div className="hidden items-center gap-6 md:flex">
                            {links.map(([label, href]) => (
                                <a key={href} href={href} aria-current={href === '/pricing' ? 'page' : undefined} className="text-sm font-medium text-slate-600 hover:text-emerald-700">{label}</a>
                            ))}
                        </div>
                        <a href="/register" className="rounded-lg bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-600 focus:ring-offset-2">Get started</a>
                    </nav>
                    <div className="mx-auto flex max-w-7xl gap-4 overflow-x-auto px-5 pb-3 md:hidden">
                        {links.map(([label, href]) => <a key={href} href={href} className="whitespace-nowrap text-sm font-medium text-slate-600 hover:text-emerald-700">{label}</a>)}
                    </div>
                </header>

                <main id="main-content">
                    <section className="bg-gradient-to-br from-slate-950 via-slate-900 to-emerald-950 text-white">
                        <div className="mx-auto max-w-7xl px-5 py-16 sm:px-8 lg:py-20">
                            <p className="text-sm font-bold uppercase tracking-[0.2em] text-emerald-300">Junction Systems · Optional support</p>
                            <h1 className="mt-5 max-w-4xl text-4xl font-extrabold leading-tight sm:text-5xl">Assisted onboarding, <span className="text-emerald-300">on your terms.</span></h1>
                            <p className="mt-5 max-w-3xl text-lg leading-8 text-slate-300">Get help configuring your Junction WA workspace and integrations. Prefer to do it yourself? Creating an account and setting up your workspace remains free.</p>
                            <div className="mt-8 flex flex-wrap gap-3">
                                <a href="/register" className="rounded-lg bg-emerald-600 px-5 py-3 font-semibold text-white hover:bg-emerald-500">Create a free account</a>
                                <a href="/pricing" className="rounded-lg border border-slate-500 px-5 py-3 font-semibold text-white hover:bg-white/10">View platform pricing</a>
                            </div>
                        </div>
                    </section>

                    <section className="mx-auto max-w-7xl px-5 py-14 sm:px-8 lg:py-16">
                        <div className="max-w-3xl">
                            <p className="font-semibold uppercase tracking-wider text-emerald-700">One-time setup packages</p>
                            <h2 className="mt-3 text-3xl font-extrabold">Choose the level of help you need</h2>
                            <p className="mt-4 leading-7 text-slate-600">Package details and fees are shown below. Assisted onboarding is optional and is not a recurring subscription.</p>
                        </div>

                        {packages.length > 0 ? (
                            <div className="mt-9 grid gap-6 md:grid-cols-2 xl:grid-cols-3">
                                {packages.map((item, index) => (
                                    <article key={item.id} className={`flex flex-col rounded-2xl border bg-white p-7 shadow-sm ${index === 0 ? 'border-emerald-300' : 'border-slate-200'}`}>
                                        <div className="flex-1">
                                            <h3 className="text-xl font-bold">{item.name}</h3>
                                            {item.description && <p className="mt-3 text-sm leading-6 text-slate-600">{item.description}</p>}
                                            <p className="mt-6 text-3xl font-extrabold tracking-tight text-slate-950">{item.currency} {Number(item.price).toLocaleString()}</p>
                                            <p className="mt-1 text-xs font-medium text-slate-500">One-time fee · Not recurring</p>
                                            {Object.entries(item.feature_scope || {}).filter(([, enabled]) => enabled).length > 0 && <div className="mt-6"><h4 className="text-sm font-semibold text-slate-900">Included setup tasks</h4><ul className="mt-3 space-y-2 text-sm text-slate-700">{Object.entries(item.feature_scope || {}).filter(([, enabled]) => enabled).map(([key]) => <li key={key} className="flex items-start gap-3"><span aria-hidden="true" className="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-xs font-bold text-emerald-700">✓</span><span>{featureCatalogue[key]?.label ?? key}</span></li>)}</ul></div>}{Object.entries(item.feature_entitlements || {}).filter(([, enabled]) => enabled).length > 0 && <div className="mt-6"><h4 className="text-sm font-semibold text-slate-900">Product features included in setup scope</h4><ul className="mt-3 space-y-2 text-sm text-slate-700">{Object.entries(item.feature_entitlements || {}).filter(([, enabled]) => enabled).map(([key]) => <li key={key} className="flex items-start gap-3"><span aria-hidden="true" className="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-xs font-bold text-emerald-700">✓</span><span>{productFeatureCatalogue[key]?.label ?? key}</span></li>)}</ul><p className="mt-2 text-xs text-slate-500">Setup scope only; recurring product access is controlled by your subscription plan.</p></div>}{item.features.length > 0 && (
                                                <ul className="mt-6 space-y-3 text-sm text-slate-700">
                                                    {item.features.map((feature, featureIndex) => (
                                                        <li key={featureIndex} className="flex items-start gap-3">
                                                            <span aria-hidden="true" className="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-xs font-bold text-emerald-700">✓</span>
                                                            <span>{feature}</span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}
                                        </div>
                                        <div className="mt-8 flex flex-col gap-3">
                                            <a href="/assisted-onboarding" className="inline-flex justify-center rounded-lg bg-emerald-600 px-4 py-3 text-sm font-semibold text-white hover:bg-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-600 focus:ring-offset-2">Request assisted setup</a>
                                            <a href="/register" className="inline-flex justify-center rounded-lg border border-slate-300 px-4 py-3 text-sm font-semibold text-slate-700 hover:border-emerald-600 hover:text-emerald-800">Create free account</a>
                                        </div>
                                    </article>
                                ))}
                            </div>
                        ) : (
                            <div className="mt-9 rounded-2xl border border-slate-200 bg-slate-50 p-8">
                                <h3 className="text-lg font-bold">No assisted setup packages are published yet</h3>
                                <p className="mt-2 text-sm leading-6 text-slate-600">You can still create a free account and configure your workspace yourself.</p>
                                <a href="/register" className="mt-5 inline-flex rounded-lg bg-emerald-600 px-5 py-3 text-sm font-semibold text-white hover:bg-emerald-700">Create a free account</a>
                            </div>
                        )}

                        <div className="mt-10 rounded-2xl border border-emerald-100 bg-emerald-50/70 p-6 sm:p-7">
                            <h3 className="font-bold text-slate-900">Third-party provider charges are separate</h3>
                            <p className="mt-2 text-sm leading-6 text-slate-600">WhatsApp/Meta, Groq, email, Google and other connected provider usage charges remain payable directly by your business to those providers. Selecting a package does not trigger a payment or activate any paid third-party service.</p>
                        </div>
                    </section>
                </main>

                <footer className="border-t border-slate-200 bg-slate-950 text-slate-300">
                    <div className="mx-auto grid max-w-7xl gap-8 px-5 py-10 sm:px-8 md:grid-cols-2">
                        <div>
                            <a href="/" className="rounded focus:outline-none focus:ring-2 focus:ring-emerald-400"><Brand light /></a>
                            <p className="mt-3 max-w-md text-sm leading-6 text-slate-400">WhatsApp business automation by Junction Systems. Configurable workflows, provider-owned integrations and human handover.</p>
                        </div>
                        <div className="flex flex-wrap gap-x-6 gap-y-3 text-sm md:justify-end">
                            {[...links, ['Terms', '/terms'], ['Privacy', '/privacy']].map(([label, href]) => <a key={href} href={href} className="hover:text-white">{label}</a>)}
                        </div>
                    </div>
                    <div className="border-t border-white/10 px-5 py-4 text-center text-xs text-slate-500">© {new Date().getFullYear()} Junction Systems. All rights reserved.</div>
                </footer>
            </div>
        </>
    );
}
