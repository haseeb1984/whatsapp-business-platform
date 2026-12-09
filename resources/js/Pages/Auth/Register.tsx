import { Head, Link, useForm, usePage } from '@inertiajs/react';
import Brand from '../../Components/Brand';

type OnboardingPackage = { id: string; name: string; price: string; currency: string };
type Props = { onboardingPackages: OnboardingPackage[] };

export default function Register() {
    const { onboardingPackages } = usePage<Props>().props;
    const form = useForm({ name: '', email: '', business_name: '', business_type: '', timezone: 'Asia/Karachi', password: '', password_confirmation: '', onboarding_package_id: '', phone: '', consent_to_contact: false });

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
                <section className="rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <h2 className="font-semibold">Assisted onboarding (optional)</h2>
                    <p className="mt-1 text-sm text-slate-600">Self-service is free. If you want Junction Systems to configure your workspace, choose a one-time package now. Its invoice will be separate from any subscription and will not recur.</p>
                    <label className="mt-3 block text-sm font-medium">One-time setup package
                        <select value={form.data.onboarding_package_id} onChange={e => form.setData('onboarding_package_id', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2">
                            <option value="">No thanks — I will set it up myself (Free)</option>
                            {onboardingPackages.map(item => <option key={item.id} value={item.id}>{item.name} — {item.currency} {Number(item.price).toLocaleString()} (one-time)</option>)}
                        </select>
                        {form.errors.onboarding_package_id && <span className="mt-1 block text-sm text-red-600">{form.errors.onboarding_package_id}</span>}
                    </label>
                    {form.data.onboarding_package_id && <>
                        <label className="mt-3 block text-sm font-medium">Contact phone
                            <input value={form.data.phone} onChange={e => form.setData('phone', e.target.value)} required={!!form.data.onboarding_package_id} maxLength={40} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2" />
                            {form.errors.phone && <span className="mt-1 block text-sm text-red-600">{form.errors.phone}</span>}
                        </label>
                        <label className="mt-3 flex items-start gap-2 text-sm"><input type="checkbox" checked={form.data.consent_to_contact} onChange={e => form.setData('consent_to_contact', e.target.checked)} required className="mt-1" /><span>I agree that Junction Systems may contact me to arrange the assisted onboarding service.</span></label>
                        {form.errors.consent_to_contact && <span className="mt-1 block text-sm text-red-600">{form.errors.consent_to_contact}</span>}
                    </>}
                </section>
                <button disabled={form.processing} className="w-full rounded-lg bg-emerald-600 px-4 py-2.5 font-medium text-white disabled:opacity-50">Create workspace</button>
            </form>
            <p className="mt-6 text-sm text-slate-600">Already registered? <Link href="/login" className="font-medium text-emerald-700 underline">Sign in</Link></p>
        </main>
    );
}
