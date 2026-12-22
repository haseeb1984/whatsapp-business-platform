import { Head, useForm } from '@inertiajs/react';

type Props = { secret: string; provisioningUri: string };

export default function PlatformMfaSetup({ secret, provisioningUri }: Props) {
    const form = useForm({ code: '', password: '' });

    function submit(event: React.FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post('/platform/mfa/setup');
    }

    return (
        <main className="mx-auto flex min-h-screen max-w-xl flex-col justify-center px-6 py-12">
            <Head title="Secure platform administrator account" />
            <h1 className="text-2xl font-semibold">Set up two-factor authentication</h1>
            <p className="mt-3 text-sm text-slate-600">Platform administrator access requires an authenticator app. Add this account using the secret below, then enter the current six-digit code.</p>
            <section className="mt-6 rounded-xl border border-slate-200 p-5">
                <h2 className="font-medium">Authenticator setup key</h2>
                <code className="mt-3 block break-all rounded-lg bg-slate-100 p-3 text-sm">{secret}</code>
                <a className="mt-3 inline-block text-sm underline" href={provisioningUri}>Open authenticator setup link</a>
                <p className="mt-2 text-xs text-slate-600">Keep this key private. Do not share it or send it to anyone.</p>
            </section>
            <form onSubmit={submit} className="mt-6 space-y-4">
                <label className="block text-sm font-medium">Six-digit authenticator code
                    <input inputMode="numeric" autoComplete="one-time-code" value={form.data.code} onChange={e => form.setData('code', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" required />
                </label>
                {form.errors.code && <p role="alert" className="text-sm text-red-700">{form.errors.code}</p>}
                <label className="block text-sm font-medium">Confirm your account password
                    <input type="password" autoComplete="current-password" value={form.data.password} onChange={e => form.setData('password', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" required />
                </label>
                {form.errors.password && <p role="alert" className="text-sm text-red-700">{form.errors.password}</p>}
                <button disabled={form.processing} className="w-full rounded-lg bg-slate-900 px-4 py-2.5 font-medium text-white disabled:opacity-50">Enable two-factor authentication</button>
            </form>
        </main>
    );
}
