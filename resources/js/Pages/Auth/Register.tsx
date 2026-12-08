import { Head, Link, useForm } from '@inertiajs/react';
import Brand from '../../Components/Brand';

export default function Register() {
    const form = useForm({ name: '', email: '', business_name: '', business_type: '', timezone: 'Asia/Karachi', password: '', password_confirmation: '' });

    function submit(event: React.FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post('/register');
    }

    return (
        <main className="mx-auto flex min-h-screen max-w-md flex-col justify-center rounded-3xl border border-slate-100 bg-white shadow-xl px-6 py-12">
            <Head title="Create workspace" />
            <a href="/" className="mb-8 inline-flex self-start rounded focus:outline-none focus:ring-2 focus:ring-emerald-600"><Brand /></a>
            <h1 className="text-2xl font-semibold">Create your business workspace</h1>
            <p className="mt-2 text-sm text-slate-600">One account and workspace to get started. Choose the business type so Junction WA can show the right tools and workflows. You can configure integrations later.</p>
            <form onSubmit={submit} className="mt-8 space-y-4">
                {([
                    ['name', 'Your name', 'text'],
                    ['email', 'Work email', 'email'],
                    ['business_name', 'Business name', 'text'],
                    ['timezone', 'Timezone (IANA)', 'text'],
                    ['password', 'Password (at least 12 characters)', 'password'],
                    ['password_confirmation', 'Confirm password', 'password'],
                ] as const).map(([field, label, type]) => (
                    <label key={field} className="block text-sm font-medium">{label}
                        <input type={type} autoComplete={field === 'password_confirmation' ? 'new-password' : field === 'password' ? 'new-password' : field} value={form.data[field]} onChange={e => form.setData(field, e.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" required />
                        {form.errors[field] && <span className="mt-1 block text-sm text-red-600">{form.errors[field]}</span>}
                    </label>
                ))}
                <label className="block text-sm font-medium">Business type
                    <select value={form.data.business_type} onChange={e => form.setData('business_type', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2" required>
                        <option value="" disabled>Select your business type</option>
                        <option value="retail">Retail / E-commerce</option>
                        <option value="salon_beauty">Salon / Beauty</option>
                        <option value="restaurant">Restaurant / Food</option>
                        <option value="professional_services">Professional Services</option>
                        <option value="clinic">Clinic / Healthcare</option>
                    </select>
                    {form.errors.business_type && <span className="mt-1 block text-sm text-red-600">{form.errors.business_type}</span>}
                </label>
                <button disabled={form.processing} className="w-full rounded-lg bg-emerald-600 px-4 py-2.5 font-medium text-white disabled:opacity-50">Create workspace</button>
            </form>
            <p className="mt-6 text-sm text-slate-600">Already registered? <Link href="/login" className="font-medium text-emerald-700 underline">Sign in</Link></p>
        </main>
    );
}
