import { Head, router, useForm, usePage } from '@inertiajs/react';
import FormErrorSummary from '@/Components/FormErrorSummary';

type Props = {
    groq: { configured: boolean; model: string; base_url: string };
    errors?: Record<string, string>;
};

export default function AiProviderSettings() {
    const { groq, errors = {} } = usePage<Props>().props;
    const form = useForm({ api_key: '' });

    function save(event: React.FormEvent) {
        event.preventDefault();
        form.put('/business/integrations/ai/groq', {
            onSuccess: () => form.reset('api_key'),
        });
    }

    return (
        <main className="min-h-screen bg-slate-50 px-5 py-8 sm:px-8">
            <Head title="AI provider settings" />
            <div className="mx-auto max-w-3xl">
                <a href="/dashboard" className="text-sm text-blue-700 hover:underline">← Dashboard</a>
                <h1 className="mt-4 text-3xl font-bold text-slate-900">AI provider settings</h1>
                <p className="mt-2 text-slate-600">Connect your own Groq account. AI requests from this workspace use your API key and are billed by Groq to your account.</p>
                <section className="mt-6 rounded-xl border border-slate-200 bg-white p-5">
                    <h2 className="text-lg font-semibold text-slate-900">Groq connection</h2>
                    <p className="mt-2 text-sm text-slate-600">Status: <strong className={groq.configured ? 'text-emerald-700' : 'text-amber-700'}>{groq.configured ? 'API key configured' : 'Not configured'}</strong></p>
                    <p className="mt-1 text-sm text-slate-600">Model: {groq.model}</p>
                    <form onSubmit={save} className="mt-5 space-y-3">
                        <label htmlFor="groq-api-key" className="block text-sm font-medium text-slate-700">Groq API key</label>
                        <input id="groq-api-key" type="password" autoComplete="new-password" value={form.data.api_key}
                            onChange={event => form.setData('api_key', event.target.value)}
                            placeholder={groq.configured ? 'Enter a replacement key; saved key is never displayed' : 'Paste your Groq API key'}
                            className="block w-full rounded-lg border border-slate-300 px-3 py-2 text-slate-900" />
                        {form.errors.api_key && <p className="text-sm text-red-700">{form.errors.api_key}</p>}
                        <FormErrorSummary errors={errors} />
                        <button disabled={form.processing || form.data.api_key.length === 0} className="rounded-lg bg-blue-700 px-4 py-2 font-semibold text-white disabled:opacity-50">Save encrypted API key</button>
                    </form>
                    {groq.configured && <div className="mt-5 flex flex-wrap gap-2 border-t border-slate-100 pt-4">
                        <button type="button" onClick={() => router.post('/business/integrations/ai/groq/test')} className="rounded-lg border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-700">Test connection</button>
                        <button type="button" onClick={() => router.delete('/business/integrations/ai/groq')} className="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-700">Remove key</button>
                    </div>}
                    <p className="mt-4 text-xs text-slate-500">Your key is encrypted before storage, is never sent back to this page, and is not visible to the Platform Owner. Do not share it in chat or email.</p>
                </section>
            </div>
        </main>
    );
}
