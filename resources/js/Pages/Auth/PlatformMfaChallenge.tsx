import { Head, useForm } from '@inertiajs/react';

export default function PlatformMfaChallenge() {
    const form = useForm({ code: '' });

    function submit(event: React.FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post('/platform/mfa/challenge');
    }

    return (
        <main className="mx-auto flex min-h-screen max-w-md flex-col justify-center px-6 py-12">
            <Head title="Administrator verification" />
            <h1 className="text-2xl font-semibold">Verify it’s you</h1>
            <p className="mt-2 text-sm text-slate-600">Enter the six-digit code from your authenticator app. You can also use one of your unused recovery codes.</p>
            <form onSubmit={submit} className="mt-8 space-y-4">
                <label className="block text-sm font-medium">Authenticator or recovery code
                    <input autoFocus autoComplete="one-time-code" value={form.data.code} onChange={e => form.setData('code', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" required />
                </label>
                {form.errors.code && <p role="alert" className="text-sm text-red-700">{form.errors.code}</p>}
                <button disabled={form.processing} className="w-full rounded-lg bg-slate-900 px-4 py-2.5 font-medium text-white disabled:opacity-50">Verify and continue</button>
            </form>
            <form method="post" action="/logout" className="mt-4 text-center">
                <input type="hidden" name="_token" value={(document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content ?? ''} />
                <button className="text-sm underline">Sign out</button>
            </form>
        </main>
    );
}
