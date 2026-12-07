import { Head, usePage } from '@inertiajs/react';

type DiagnosticValue = string | number | null | Record<string, string | number | null>;

type Props = {
    grant: { id: string; purpose: string; scopes: string[]; approved_at: string | null; expires_at: string | null };
    tenant: { name: string; slug: string };
    diagnostics: Record<string, Record<string, DiagnosticValue>>;
};

export default function SupportAccessDiagnostics() {
    const { grant, tenant, diagnostics } = usePage<Props>().props;

    return (
        <main className="min-h-screen bg-slate-950 px-5 py-8 text-slate-100">
            <Head title="Consent-scoped support diagnostics" />
            <div className="mx-auto max-w-4xl">
                <a href="/platform/support-access" className="text-sm text-violet-300">← Support access approvals</a>
                <h1 className="mt-4 text-3xl font-bold">Read-only diagnostics</h1>
                <p className="mt-2 text-sm text-slate-300">{tenant.name} · {tenant.slug}</p>
                <div className="mt-5 rounded-xl border border-amber-800 bg-amber-950/30 p-4 text-sm text-amber-200">
                    Limited to tenant-approved scopes. This view contains configuration identifiers and aggregate counts only. It does not expose customer records, messages, credentials, tokens, or allow impersonation or mutations.
                </div>
                <div className="mt-5 rounded-xl border border-slate-800 p-4">
                    <p className="text-sm font-semibold">Approved purpose</p>
                    <p className="mt-1 text-sm text-slate-300">{grant.purpose}</p>
                    <p className="mt-2 text-xs text-slate-400">Expires: {grant.expires_at ? new Date(grant.expires_at).toLocaleString() : 'Not available'}</p>
                    <p className="mt-1 text-xs text-slate-400">Approved scopes: {grant.scopes.join(', ')}</p>
                </div>
                <section className="mt-6 space-y-3">
                    {Object.entries(diagnostics).map(([scope, values]) => (
                        <article key={scope} className="rounded-xl border border-slate-800 bg-slate-900 p-5">
                            <h2 className="font-semibold">{scope.replaceAll('_', ' ')}</h2>
                            <dl className="mt-3 grid gap-3 sm:grid-cols-2">
                                {Object.entries(values).map(([key, value]) => (
                                    <div key={key} className="rounded-lg bg-slate-950 p-3">
                                        <dt className="text-xs text-slate-400">{key.replaceAll('_', ' ')}</dt>
                                        <dd className="mt-1 break-words text-sm font-medium">{typeof value === 'object' ? Object.entries(value).map(([k, v]) => k + ': ' + String(v)).join(' · ') : String(value)}</dd>
                                    </div>
                                ))}
                            </dl>
                        </article>
                    ))}
                </section>
            </div>
        </main>
    );
}
