import { Head } from '@inertiajs/react';

type Props = { codes: string[] };

export default function PlatformMfaRecoveryCodes({ codes }: Props) {
    return (
        <main className="mx-auto flex min-h-screen max-w-xl flex-col justify-center px-6 py-12">
            <Head title="Save your recovery codes" />
            <h1 className="text-2xl font-semibold">Save your recovery codes</h1>
            <p className="mt-3 text-sm text-slate-600">Each code can be used once if you lose access to your authenticator. Store these somewhere secure. They will not be shown again.</p>
            <section className="mt-6 rounded-xl border border-slate-200 p-5">
                {codes.length > 0 ? (
                    <ol className="grid grid-cols-2 gap-3 font-mono text-sm">
                        {codes.map(code => <li key={code} className="rounded bg-slate-100 px-3 py-2">{code}</li>)}
                    </ol>
                ) : <p className="text-sm text-slate-600">Recovery codes are only displayed immediately after enrollment.</p>}
            </section>
            {codes.length > 0 && <button type="button" onClick={() => navigator.clipboard.writeText(codes.join('\n'))} className="mt-4 rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium">Copy recovery codes</button>}
            <a href="/platform" className="mt-6 inline-flex justify-center rounded-lg bg-slate-900 px-4 py-2.5 font-medium text-white">Continue to platform dashboard</a>
        </main>
    );
}
