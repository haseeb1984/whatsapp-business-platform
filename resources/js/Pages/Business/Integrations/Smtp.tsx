import { Head, router, useForm, usePage } from '@inertiajs/react';

type Props = {
    smtp: {
        configured: boolean; host: string; port: number; encryption: 'tls' | 'ssl' | 'none';
        username: string; from_address: string; from_name: string; password_configured: boolean;
    };
    errors?: Record<string, string>;
};

export default function SmtpSettings() {
    const { smtp, errors = {} } = usePage<Props>().props;
    const form = useForm({
        host: smtp.host, port: String(smtp.port), encryption: smtp.encryption,
        username: smtp.username, password: '', from_address: smtp.from_address, from_name: smtp.from_name,
    });

    function save(event: React.FormEvent) {
        event.preventDefault();
        form.transform(data => ({ ...data, port: Number(data.port) })).put('/business/integrations/email/smtp', {
            onSuccess: () => form.reset('password'),
        });
    }

    const field = (name: keyof typeof form.data, label: string, type = 'text') => (
        <label className="block text-sm font-medium text-slate-700">{label}
            <input type={type} value={String(form.data[name])}
                onChange={event => form.setData(name, event.target.value as never)}
                className="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-slate-900" />
            {form.errors[name] && <span className="mt-1 block text-xs text-red-700">{form.errors[name]}</span>}
        </label>
    );

    return (
        <main className="min-h-screen bg-slate-50 px-5 py-8 sm:px-8">
            <Head title="Email / SMTP settings" />
            <div className="mx-auto max-w-3xl">
                <a href="/dashboard" className="text-sm text-blue-700 hover:underline">← Dashboard</a>
                <h1 className="mt-4 text-3xl font-bold text-slate-900">Email / SMTP settings</h1>
                <p className="mt-2 text-slate-600">Connect your own email provider. Outgoing workspace emails use these credentials and any provider charges belong to your email account.</p>
                <section className="mt-6 rounded-xl border border-slate-200 bg-white p-5">
                    <p className="text-sm">Status: <strong className={smtp.configured ? 'text-emerald-700' : 'text-amber-700'}>{smtp.configured ? 'Configured' : 'Not configured'}</strong></p>
                    <form onSubmit={save} className="mt-5 grid gap-4 sm:grid-cols-2">
                        {field('host', 'SMTP host')}
                        {field('port', 'SMTP port', 'number')}
                        <label className="block text-sm font-medium text-slate-700">Encryption
                            <select value={form.data.encryption} onChange={event => form.setData('encryption', event.target.value as 'tls' | 'ssl' | 'none')} className="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2">
                                <option value="tls">STARTTLS / TLS</option><option value="ssl">SSL</option><option value="none">None (not recommended)</option>
                            </select>
                        </label>
                        {field('username', 'SMTP username')}
                        {field('password', smtp.password_configured ? 'SMTP password (leave blank to keep saved password)' : 'SMTP password', 'password')}
                        {field('from_address', 'Sender email', 'email')}
                        {field('from_name', 'Sender name')}
                        <div className="sm:col-span-2">
                            {errors.smtp && <p className="mb-2 text-sm text-red-700">{errors.smtp}</p>}
                            <button disabled={form.processing} className="rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white disabled:opacity-50">Save encrypted SMTP settings</button>
                        </div>
                    </form>
                    {smtp.configured && <div className="mt-5 flex flex-wrap gap-2 border-t border-slate-100 pt-4">
                        <button type="button" onClick={() => router.post('/business/integrations/email/smtp/test')} className="rounded-lg border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-700">Send test email to my login email</button>
                        <button type="button" onClick={() => router.delete('/business/integrations/email/smtp')} className="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-700">Remove SMTP settings</button>
                    </div>}
                    <p className="mt-4 text-xs text-slate-500">Password is encrypted at rest and never displayed again. Test messages only go to your signed-in account email.</p>
                </section>
            </div>
        </main>
    );
}
