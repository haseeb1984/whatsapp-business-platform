import { Head, Link, useForm, usePage } from '@inertiajs/react';
import Brand from '../../Components/Brand';

type Feature = { label: string; group: string };
type OnboardingPackage = { id: string; name: string; price: string; currency: string; feature_entitlements: Record<string, boolean> | null };
type SubscriptionPlan = { id: string; name: string; description: string | null; currency: string; monthly_price: string | null; yearly_price: string | null; features: string[]; feature_entitlements: Record<string, boolean> | null; is_contact_sales: boolean };
type Props = { onboardingPackages: OnboardingPackage[]; subscriptionPlans: SubscriptionPlan[]; selectedPlanId: string | null; productFeatureCatalogue: Record<string, Feature> };

export default function Register() {
    const { onboardingPackages, subscriptionPlans, selectedPlanId, productFeatureCatalogue } = usePage<Props>().props;
    const initialPlan = subscriptionPlans.find(plan => plan.id === selectedPlanId);
    const initialBillingCycle = initialPlan && !initialPlan.monthly_price && initialPlan.yearly_price ? 'yearly' : 'monthly';
    const form = useForm({
        name: '', email: '', business_name: '', business_type: '', timezone: 'Asia/Karachi',
        password: '', password_confirmation: '', subscription_plan_id: selectedPlanId || '', billing_cycle: initialBillingCycle,
        onboarding_package_id: '', phone: '', consent_to_contact: false,
    });
    const selectedPlan = subscriptionPlans.find(plan => plan.id === form.data.subscription_plan_id);
    const selectedPackage = onboardingPackages.find(item => item.id === form.data.onboarding_package_id);
    const planPrice = selectedPlan ? (form.data.billing_cycle === 'yearly' ? selectedPlan.yearly_price : selectedPlan.monthly_price) : null;
    const currencyMismatch = !!(selectedPlan && selectedPackage && selectedPlan.currency !== selectedPackage.currency);

    function submit(event: React.FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post('/register');
    }

    return (
        <main className="mx-auto flex min-h-screen max-w-xl flex-col justify-center rounded-3xl border border-slate-100 bg-white px-6 py-12 shadow-xl">
            <Head title="Create workspace" />
            <a href="/" className="mb-8 inline-flex self-start rounded focus:outline-none focus:ring-2 focus:ring-emerald-600"><Brand /></a>
            <h1 className="text-2xl font-semibold">Create your business workspace</h1>
            <p className="mt-2 text-sm text-slate-600">Create one account and workspace. Select a subscription plan now or finish setup first and subscribe later from Billing.</p>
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
                    </select>
                    {form.errors.business_type && <span className="mt-1 block text-sm text-red-600">{form.errors.business_type}</span>}
                </label>

                <section className="rounded-xl border border-slate-200 p-4">
                    <h2 className="font-semibold">Junction WA subscription</h2>
                    <p className="mt-1 text-sm text-slate-600">Choose a published plan and billing cycle. The subscription starts only after your manual payment proof is approved. You can also create your workspace first and subscribe later.</p>
                    <label className="mt-3 block text-sm font-medium">Subscription plan
                        <select value={form.data.subscription_plan_id} onChange={e => { const plan = subscriptionPlans.find(item => item.id === e.target.value); form.setData('subscription_plan_id', e.target.value); if (plan && !plan.monthly_price && plan.yearly_price) form.setData('billing_cycle', 'yearly'); else if (plan && plan.monthly_price && !plan.yearly_price) form.setData('billing_cycle', 'monthly'); }} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2">
                            <option value="">I'll choose a plan later</option>
                            {subscriptionPlans.filter(plan => !plan.is_contact_sales).map(plan => <option key={plan.id} value={plan.id}>{plan.name} · {plan.currency}</option>)}
                        </select>
                        {form.errors.subscription_plan_id && <span className="mt-1 block text-sm text-red-600">{form.errors.subscription_plan_id}</span>}
                    </label>
                    {selectedPlan && <>
                        {selectedPlan.description && <p className="mt-2 text-sm text-slate-600">{selectedPlan.description}</p>}
                        {Object.entries(selectedPlan.feature_entitlements || {}).some(([, enabled]) => enabled) && <div className="mt-2"><p className="text-xs font-semibold text-slate-700">Included product features</p><ul className="mt-1 list-disc space-y-1 pl-5 text-sm text-slate-600">{Object.entries(selectedPlan.feature_entitlements || {}).filter(([, enabled]) => enabled).map(([key]) => <li key={key}>{productFeatureCatalogue[key]?.label ?? key.replaceAll('_', ' ')}</li>)}</ul></div>}{selectedPlan.features?.length > 0 && <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-slate-600">{selectedPlan.features.map((feature, index) => <li key={index}>{feature}</li>)}</ul>}
                        <label className="mt-3 block text-sm font-medium">Billing cycle
                            <select value={form.data.billing_cycle} onChange={e => form.setData('billing_cycle', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2">
                                <option value="monthly" disabled={!selectedPlan.monthly_price}>Monthly{selectedPlan.monthly_price ? ` · ${selectedPlan.currency} ${Number(selectedPlan.monthly_price).toLocaleString()}` : ' · Not available'}</option>
                                <option value="yearly" disabled={!selectedPlan.yearly_price}>Yearly{selectedPlan.yearly_price ? ` · ${selectedPlan.currency} ${Number(selectedPlan.yearly_price).toLocaleString()}` : ' · Not available'}</option>
                            </select>
                            {form.errors.billing_cycle && <span className="mt-1 block text-sm text-red-600">{form.errors.billing_cycle}</span>}
                        </label>
                        <p className="mt-3 rounded-lg bg-slate-50 p-3 text-sm font-semibold">Subscription: {selectedPlan.currency} {planPrice ? Number(planPrice).toLocaleString() : 'Price unavailable'} / {form.data.billing_cycle === 'yearly' ? 'year' : 'month'}</p>
                    </>}
                </section>

                <section className="rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <h2 className="font-semibold">Assisted onboarding (optional)</h2>
                    <p className="mt-1 text-sm text-slate-600">Self-service has no assisted-onboarding fee; your subscription is billed separately. If you want Junction Systems to configure your workspace, choose a one-time package. It is added to your initial invoice only and will never recur with subscription renewals. If you skip it now, you can purchase it later from Billing.</p>
                    <label className="mt-3 block text-sm font-medium">One-time setup package
                        <select value={form.data.onboarding_package_id} onChange={e => form.setData('onboarding_package_id', e.target.value)} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2">
                            <option value="">No thanks — I'll set it up myself (No onboarding fee)</option>
                            {onboardingPackages.map(item => <option key={item.id} value={item.id}>{item.name} — {item.currency} {Number(item.price).toLocaleString()} (one-time)</option>)}
                        </select>
                        {form.errors.onboarding_package_id && <span className="mt-1 block text-sm text-red-600">{form.errors.onboarding_package_id}</span>}
                    </label>
                    {form.data.onboarding_package_id && <>{selectedPackage && Object.entries(selectedPackage.feature_entitlements || {}).some(([, enabled]) => enabled) && <div className="mt-3 rounded-lg bg-white p-3"><p className="text-xs font-semibold text-slate-700">Included product feature setup scope</p><ul className="mt-1 list-disc space-y-1 pl-5 text-sm text-slate-600">{Object.entries(selectedPackage.feature_entitlements || {}).filter(([, enabled]) => enabled).map(([key]) => <li key={key}>{productFeatureCatalogue[key]?.label ?? key.replaceAll('_', ' ')}</li>)}</ul><p className="mt-2 text-xs text-slate-500">One-time setup scope; recurring access is controlled by the subscription plan.</p></div>}
                        <label className="mt-3 block text-sm font-medium">Contact phone
                            <input value={form.data.phone} onChange={e => form.setData('phone', e.target.value)} required maxLength={40} className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2" />
                            {form.errors.phone && <span className="mt-1 block text-sm text-red-600">{form.errors.phone}</span>}
                        </label>
                        <label className="mt-3 flex items-start gap-2 text-sm"><input type="checkbox" checked={form.data.consent_to_contact} onChange={e => form.setData('consent_to_contact', e.target.checked)} required className="mt-1" /><span>I agree that Junction Systems may contact me to arrange the assisted onboarding service.</span></label>
                        {form.errors.consent_to_contact && <span className="mt-1 block text-sm text-red-600">{form.errors.consent_to_contact}</span>}
                    </>}
                    {currencyMismatch && <p role="alert" className="mt-3 text-sm font-medium text-red-700">Your subscription and onboarding package use different currencies. Select a package in {selectedPlan?.currency} or choose a matching subscription plan.</p>}
                </section>
                {form.errors && Object.keys(form.errors).filter(key => !['name','email','business_name','business_type','timezone','password','password_confirmation','subscription_plan_id','billing_cycle','onboarding_package_id','phone','consent_to_contact'].includes(key)).map(key => <p key={key} role="alert" className="text-sm text-red-600">{form.errors[key]}</p>)}
                <button disabled={form.processing || currencyMismatch} className="w-full rounded-lg bg-emerald-600 px-4 py-2.5 font-medium text-white disabled:opacity-50">Create workspace</button>
            </form>
            <p className="mt-6 text-sm text-slate-600">Already registered? <Link href="/login" className="font-medium text-emerald-700 underline">Sign in</Link></p>
        </main>
    );
}
