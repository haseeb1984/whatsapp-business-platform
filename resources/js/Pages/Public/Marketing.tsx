import { Head } from '@inertiajs/react';
import Brand from '../../Components/Brand';

type Plan = { id: string; name: string; description: string | null; currency: string; monthly_price: string | null; yearly_price: string | null; features: string[]; is_contact_sales: boolean };\ntype Props = { page: 'home' | 'about' | 'pricing' | 'contact' | 'terms' | 'privacy'; plans?: Plan[] };

const pageCopy: Record<Props['page'], { title: string; description: string }> = {
    home: { title: 'WhatsApp Business Automation, Built Around Your Business', description: 'Junction WA helps businesses answer customers, manage conversations and appointments, and hand over to staff when needed.' },
    about: { title: 'About Junction WA', description: 'A configurable WhatsApp business automation platform by Junction Systems.' },
    pricing: { title: 'Simple, Transparent Pricing', description: 'Start with free self-service setup. Assisted onboarding is optional and charged once.' },
    contact: { title: 'Talk to Junction Systems', description: 'Contact our team about Junction WA, onboarding and business requirements.' },
    terms: { title: 'Terms & Conditions', description: 'Important terms for using Junction WA.' },
    privacy: { title: 'Privacy Policy', description: 'How Junction WA is designed to handle business and customer information.' },
};

const links = [
    ['Home', '/'],
    ['About', '/about'],
    ['Pricing', '/pricing'],
    ['Contact', '/contact'],
];

export default function Marketing({ page = 'home', plans = [] }: Props) {
    const copy = pageCopy[page] ?? pageCopy.home;

    return (
        <>
            <Head title={copy.title}>
                <meta name="description" content={copy.description} />
                <meta name="robots" content="index,follow" />
            </Head>
            <div className="min-h-screen bg-white text-slate-900">
                <a href="#main-content" className="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-white focus:px-4 focus:py-3 focus:text-emerald-800 focus:shadow-lg">Skip to content</a>
                <header className="border-b border-slate-200 bg-white">
                    <nav aria-label="Main navigation" className="mx-auto flex max-w-7xl items-center justify-between gap-6 px-5 py-4 sm:px-8">
                        <a href="/" className="rounded focus:outline-none focus:ring-2 focus:ring-emerald-600"><Brand /></a>
                        <div className="hidden items-center gap-6 md:flex">
                            {links.map(([label, href]) => <a key={href} href={href} aria-current={(page === 'home' && href === '/') || href === `/${page}` ? 'page' : undefined} className="text-sm font-medium text-slate-600 hover:text-emerald-700">{label}</a>)}
                        </div>
                        <a href="/register" className="rounded-lg bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 focus:outline-none focus:ring-2 focus:ring-emerald-600 focus:ring-offset-2">Get started</a>
                    </nav>
                    <div className="mx-auto flex max-w-7xl gap-4 overflow-x-auto px-5 pb-3 md:hidden">
                        {links.map(([label, href]) => <a key={href} href={href} className="whitespace-nowrap text-sm font-medium text-slate-600">{label}</a>)}
                    </div>
                </header>

                <main id="main-content">
                    {page === 'home' && (
                        <>
                            <section className="bg-gradient-to-br from-slate-950 via-slate-900 to-emerald-950 text-white">
                                <div className="mx-auto grid max-w-7xl gap-12 px-5 py-20 sm:px-8 lg:grid-cols-2 lg:items-center lg:py-28">
                                    <div>
                                        <p className="text-sm font-bold uppercase tracking-[0.2em] text-emerald-300">By Junction Systems</p>
                                        <h1 className="mt-5 text-4xl font-extrabold leading-tight sm:text-5xl lg:text-6xl">Your WhatsApp front desk. <span className="text-emerald-300">Your rules.</span></h1>
                                        <p className="mt-6 max-w-2xl text-lg leading-8 text-slate-300">Help customers get answers, request appointments or reservations, and reach your team — with automation grounded in the information your business approves.</p>
                                        <div className="mt-8 flex flex-wrap gap-3">
                                            <a href="/register" className="rounded-lg bg-emerald-600 px-5 py-3 font-semibold text-white hover:bg-emerald-500">Create a free account</a>
                                            <a href="/contact" className="rounded-lg border border-slate-500 px-5 py-3 font-semibold text-white hover:bg-white/10">Talk to our team</a>
                                        </div>
                                        <p className="mt-5 text-sm text-slate-400">No forced third-party subscriptions. Connect the services your business owns.</p>
                                    </div>
                                    <div className="rounded-3xl border border-white/15 bg-white/5 p-6 shadow-2xl backdrop-blur">
                                        <div className="flex items-center justify-between border-b border-white/10 pb-4"><span className="font-semibold">Customer conversation</span><span className="rounded-full bg-emerald-400/15 px-3 py-1 text-xs font-semibold text-emerald-300">Human handover ready</span></div>
                                        <div className="mt-6 space-y-4 text-sm">
                                            <div className="ml-auto max-w-[85%] rounded-2xl rounded-br-sm bg-emerald-600 p-4">Hi, can I book an appointment for tomorrow?</div>
                                            <div className="max-w-[90%] rounded-2xl rounded-bl-sm bg-white/10 p-4 text-slate-200">Of course. Which service would you like? I can check the availability configured by the business.</div>
                                            <div className="ml-auto max-w-[85%] rounded-2xl rounded-br-sm bg-emerald-600 p-4">I'd like to speak to someone first.</div>
                                            <div className="max-w-[90%] rounded-2xl rounded-bl-sm bg-white/10 p-4 text-slate-200">No problem. I'll pass this conversation to the team.</div>
                                        </div>
                                        <div className="mt-6 flex items-center gap-2 border-t border-white/10 pt-4 text-xs text-slate-400"><span className="h-2 w-2 rounded-full bg-emerald-400" /> Business-controlled information · Staff in control when needed</div>
                                    </div>
                                </div>
                            </section>
                            <section className="mx-auto max-w-7xl px-5 py-16 sm:px-8">
                                <div className="max-w-3xl"><h2 className="text-3xl font-bold">One platform, different business workflows</h2><p className="mt-4 leading-7 text-slate-600">Configure the experience around the way your team works — not around a single industry template.</p></div>
                                <div className="mt-9 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                                    {[
                                        ['Retail & ecommerce', 'Product questions, order updates and customer support.'],
                                        ['Salons & beauty', 'Service information, appointment requests and staff coordination.'],
                                        ['Restaurants', 'Menu questions, table availability and reservation requests.'],
                                        ['Professional services', 'Lead qualification, FAQs and consultation scheduling.'],
                                        ['Clinics', 'Approved service information and requests routed to staff.'],
                                        ['Your business', 'Configurable FAQs, operating details and human handover.'],
                                    ].map(([title, body]) => <article key={title} className="rounded-2xl border border-slate-200 p-6"><h3 className="text-lg font-bold">{title}</h3><p className="mt-2 text-sm leading-6 text-slate-600">{body}</p></article>)}
                                </div>
                            </section>
                            <section className="bg-slate-50"><div className="mx-auto grid max-w-7xl gap-8 px-5 py-16 sm:px-8 md:grid-cols-3">
                                <div><h2 className="text-xl font-bold">Bring your own providers</h2><p className="mt-2 text-sm leading-6 text-slate-600">Use your business's own WhatsApp Business Account, Groq key, email and Google Calendar connections.</p></div>
                                <div><h2 className="text-xl font-bold">Grounded AI responses</h2><p className="mt-2 text-sm leading-6 text-slate-600">Answers use business-approved information. Unknown or sensitive requests can be handed to your team.</p></div>
                                <div><h2 className="text-xl font-bold">Your team stays in control</h2><p className="mt-2 text-sm leading-6 text-slate-600">Staff can take over conversations. Automation respects the handover state and messaging rules.</p></div>
                            </div></section>
                        </>
                    )}

                    {page === 'about' && <section className="mx-auto max-w-4xl px-5 py-20 sm:px-8"><p className="font-semibold uppercase tracking-wider text-emerald-700">About us</p><h1 className="mt-3 text-4xl font-extrabold">Technology that supports real business teams</h1><p className="mt-6 text-lg leading-8 text-slate-600">Junction WA is developed by Junction Systems to help businesses manage customer conversations through WhatsApp. It combines configurable workflows, business-approved knowledge, integrations and staff handover in one multi-tenant platform.</p><p className="mt-5 leading-7 text-slate-600">Our approach is provider-owned: each business connects and controls its own third-party accounts and usage. Junction Systems provides the platform and central onboarding experience.</p></section>}

                    {page === 'pricing' && <section className="mx-auto max-w-6xl px-5 py-20 sm:px-8">
                        <p className="font-semibold uppercase tracking-wider text-emerald-700">Pricing</p>
                        <h1 className="mt-3 text-4xl font-extrabold">Choose the plan that fits your business</h1>
                        <p className="mt-4 max-w-3xl leading-7 text-slate-600">Product subscriptions are separate from optional one-time assisted onboarding. Third-party provider usage is paid directly by your business.</p>
                        <div className="mt-10 grid gap-6 md:grid-cols-2 lg:grid-cols-3">
                            {plans.map(plan => <article key={plan.id} className="flex flex-col rounded-2xl border border-slate-200 p-7">
                                <h2 className="text-2xl font-bold">{plan.name}</h2>
                                {plan.description && <p className="mt-2 text-sm leading-6 text-slate-600">{plan.description}</p>}
                                {plan.is_contact_sales ? <p className="mt-5 text-2xl font-extrabold">Contact sales</p> : <div className="mt-5 space-y-1">
                                    {plan.monthly_price !== null && <p className="text-2xl font-extrabold">{plan.currency} {Number(plan.monthly_price).toLocaleString()} <span className="text-sm font-medium text-slate-500">/ month</span></p>}
                                    {plan.yearly_price !== null && <p className="text-sm text-slate-600">{plan.currency} {Number(plan.yearly_price).toLocaleString()} / year</p>}
                                    {plan.monthly_price === null && plan.yearly_price === null && <p className="text-xl font-bold">Pricing to be announced</p>}
                                </div>}
                                <ul className="mt-5 flex-1 space-y-2 text-sm text-slate-600">{(plan.features || []).map((feature, index) => <li key={index} className="flex gap-2"><span className="font-bold text-emerald-700">✓</span><span>{feature}</span></li>)}</ul>
                                <a href="/register" className="mt-7 inline-flex justify-center rounded-lg bg-emerald-600 px-5 py-3 font-semibold text-white hover:bg-emerald-700">{plan.is_contact_sales ? 'Contact sales' : 'Get started'}</a>
                            </article>)}
                            {plans.length === 0 && <article className="rounded-2xl border border-dashed border-slate-300 p-7 md:col-span-2 lg:col-span-3"><h2 className="text-xl font-bold">Subscription plans are being configured</h2><p className="mt-2 text-slate-600">Contact our team for current availability and pricing. You can still create a free account.</p><a href="/contact" className="mt-5 inline-flex rounded-lg bg-emerald-600 px-5 py-3 font-semibold text-white">Contact Junction Systems</a></article>}
                        </div>
                        <div className="mt-10 rounded-2xl bg-slate-50 p-7"><h2 className="text-xl font-bold">Optional assisted onboarding</h2><p className="mt-2 leading-7 text-slate-600">Need help configuring your workspace or integrations? Assisted onboarding is a separate one-time service and is never silently added to your subscription.</p><a href="/onboarding-pricing" className="mt-5 inline-flex rounded-lg border border-emerald-700 px-5 py-3 font-semibold text-emerald-800">View one-time setup packages</a></div>
                        <p className="mt-8 text-sm leading-6 text-slate-500">WhatsApp/Meta, Groq, email and Google usage charges are separate and paid by your business directly to the relevant providers. No paid third-party service is activated by creating an account.</p>
                    </section>}

                    {page === 'contact' && <section className="mx-auto max-w-3xl px-5 py-20 sm:px-8"><p className="font-semibold uppercase tracking-wider text-emerald-700">Contact</p><h1 className="mt-3 text-4xl font-extrabold">Let's discuss your workflow</h1><p className="mt-6 text-lg leading-8 text-slate-600">Tell Junction Systems about your business, WhatsApp setup or assisted onboarding needs. You can also create a free account and explore the platform.</p><div className="mt-8 flex flex-wrap gap-3"><a href="/assisted-onboarding" className="rounded-lg bg-emerald-600 px-5 py-3 font-semibold text-white">Request assisted onboarding</a><a href="/register" className="rounded-lg border border-slate-300 px-5 py-3 font-semibold">Create an account</a></div></section>}

                    {page === 'terms' && <section className="mx-auto max-w-4xl px-5 py-16 sm:px-8"><h1 className="text-4xl font-extrabold">Terms & Conditions</h1><p className="mt-3 text-sm text-slate-500">Product summary — obtain legal review before production publication.</p><div className="mt-8 space-y-6 leading-7 text-slate-600"><section><h2 className="font-bold text-slate-900">Using the platform</h2><p>You are responsible for your account, workspace members, business content and compliance with applicable laws and provider terms.</p></section><section><h2 className="font-bold text-slate-900">Third-party services</h2><p>WhatsApp/Meta, Groq, Google and email services are provided by their respective providers. You control your connected accounts and are responsible for their charges and terms.</p></section><section><h2 className="font-bold text-slate-900">Automation and human review</h2><p>Automated responses depend on the information and integrations you configure. You remain responsible for reviewing business information and handling requests that require staff judgment.</p></section><section><h2 className="font-bold text-slate-900">Availability and changes</h2><p>Features may evolve. Do not use the platform as an emergency service or as a substitute for professional judgment.</p></section></div></section>}

                    {page === 'privacy' && <section className="mx-auto max-w-4xl px-5 py-16 sm:px-8"><h1 className="text-4xl font-extrabold">Privacy Policy</h1><p className="mt-3 text-sm text-slate-500">Product summary — obtain legal review and complete controller/processor details before production publication.</p><div className="mt-8 space-y-6 leading-7 text-slate-600"><section><h2 className="font-bold text-slate-900">Information processed</h2><p>The platform processes account, workspace, configuration and customer conversation information needed to provide the service.</p></section><section><h2 className="font-bold text-slate-900">Connected providers</h2><p>When you connect WhatsApp, Google, Groq or email, relevant information is exchanged with those providers to deliver the features you enable. Provider privacy terms also apply.</p></section><section><h2 className="font-bold text-slate-900">Access and security</h2><p>Access is controlled by workspace membership and roles. Technical safeguards are used to protect credentials and tenant data.</p></section><section><h2 className="font-bold text-slate-900">Your responsibilities</h2><p>You are responsible for providing appropriate notices and obtaining permissions required to use customer information in your business workflows.</p></section></div></section>}
                </main>

                <footer className="border-t border-slate-200 bg-slate-950 text-slate-300">
                    <div className="mx-auto grid max-w-7xl gap-8 px-5 py-10 sm:px-8 md:grid-cols-2">
                        <div><a href="/" className="rounded focus:outline-none focus:ring-2 focus:ring-emerald-400"><Brand light /></a><p className="mt-3 max-w-md text-sm leading-6 text-slate-400">WhatsApp business automation by Junction Systems. Configurable workflows, provider-owned integrations and human handover.</p></div>
                        <div className="flex flex-wrap gap-x-6 gap-y-3 text-sm md:justify-end">{[...links, ['Terms', '/terms'], ['Privacy', '/privacy']].map(([label, href]) => <a key={href} href={href} className="hover:text-white">{label}</a>)}</div>
                    </div>
                    <div className="border-t border-white/10 px-5 py-4 text-center text-xs text-slate-500">© {new Date().getFullYear()} Junction Systems. All rights reserved.</div>
                </footer>
            </div>
        </>
    );
}
