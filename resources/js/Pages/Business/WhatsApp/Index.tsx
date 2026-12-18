import FormErrorSummary from '../../../Components/FormErrorSummary';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect, useRef, useState } from 'react';

type Connection = {
    id: string;
    phone_number_id: string;
    waba_id: string;
    display_phone_number: string | null;
    verified_name: string | null;
    status: 'pending' | 'active' | 'disabled';
    verified_at: string | null;
    access_token_expires_at: string | null;
    token_refresh_failed_at: string | null;
    meta_account_event: string | null;
    meta_account_event_at: string | null;
    meta_account_attention: boolean;
};
type Template = { id: string; provider_template_id: string; name: string; language: string; category: string | null; status: string; synced_at: string | null };
type EmbeddedSignup = { available: boolean; appId: string | null; configId: string | null; graphVersion: string | null };
type Props = { connections: Connection[]; templates: Template[]; embeddedSignup: EmbeddedSignup };
declare global { interface Window { FB?: { init: (options: { appId: string; autoLogAppEvents: boolean; xfbml: boolean; version: string }) => void; login: (callback: (response: { authResponse?: { code?: string } }) => void, options: { config_id: string; response_type: string; override_default_response_type: boolean; extras: { setup: Record<string, never> } }) => void }; fbAsyncInit?: () => void } }
type ConnectionForm = {
    phone_number_id: string;
    waba_id: string;
    display_phone_number: string;
    verified_name: string;
    access_token: string;
    status: 'pending' | 'disabled';
};
const emptyForm: ConnectionForm = {
    phone_number_id: '',
    waba_id: '',
    display_phone_number: '',
    verified_name: '',
    access_token: '',
    status: 'pending',
};

export default function WhatsAppConnections() {
    const { connections, templates, embeddedSignup } = usePage<Props>().props;
    const { data, setData, post, put, processing, errors, reset } = useForm<ConnectionForm>(emptyForm);
    const [editingId, setEditingId] = useState<string | null>(null);
    const [signupPin, setSignupPin] = useState('');
    const [signupMessage, setSignupMessage] = useState('');
    const signupPinRef = useRef('');
    const signupCodeRef = useRef<string | null>(null);
    const signupSessionRef = useRef<{ phone_number_id: string; waba_id: string } | null>(null);

    useEffect(() => {
        if (!embeddedSignup.available || !embeddedSignup.appId || !embeddedSignup.graphVersion) return;
        const initializeFacebookSdk = () => {
            window.FB?.init({ appId: embeddedSignup.appId as string, autoLogAppEvents: true, xfbml: false, version: embeddedSignup.graphVersion as string });
        };
        window.fbAsyncInit = initializeFacebookSdk;
        if (window.FB) initializeFacebookSdk();
        if (!window.FB && !document.getElementById('facebook-jssdk')) {
            const script = document.createElement('script');
            script.id = 'facebook-jssdk';
            script.async = true;
            script.defer = true;
            script.crossOrigin = 'anonymous';
            script.src = 'https://connect.facebook.net/en_US/sdk.js';
            document.head.appendChild(script);
        }
        const onMessage = (event: MessageEvent) => {
            let host = '';
            try { host = new URL(event.origin).hostname; } catch { return; }
            if (host !== 'facebook.com' && !host.endsWith('.facebook.com')) return;
            let message: { type?: string; event?: string; data?: { phone_number_id?: string; waba_id?: string; current_step?: string; error_message?: string } };
            try { message = typeof event.data === 'string' ? JSON.parse(event.data) : event.data; } catch { return; }
            if (!message || message.type !== 'WA_EMBEDDED_SIGNUP') return;
            if (message.event === 'FINISH' && /^\d+$/.test(message.data?.phone_number_id ?? '') && /^\d+$/.test(message.data?.waba_id ?? '')) {
                signupSessionRef.current = { phone_number_id: message.data!.phone_number_id!, waba_id: message.data!.waba_id! };
                setSignupMessage('Meta ne assets confirm kar diye. Popup mein Finish click karein; us ke baad secure token exchange automatically complete hoga.');
                finishEmbeddedSignup();
            } else if (message.event === 'FINISH_ONLY_WABA') {
                signupCodeRef.current = null; signupSessionRef.current = null;
                setSignupMessage('Meta flow mein phone number add nahi hua. Junction WA Cloud API connection ke liye phone number ke saath signup dobara complete karein.');
            } else if (message.event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING') {
                signupCodeRef.current = null; signupSessionRef.current = null;
                setSignupMessage('WhatsApp Business app coexistence onboarding abhi supported nahi. Cloud API phone-number flow select karein.');
            } else if (message.event === 'FINISH_GRANT_ONLY_API_ACCESS') {
                signupCodeRef.current = null; signupSessionRef.current = null;
                setSignupMessage('Grant-only access flow complete hua, lekin phone registration nahi hui. Cloud API phone-number flow select karein.');
            } else if (message.event === 'FINISH') {
                signupCodeRef.current = null; signupSessionRef.current = null;
                setSignupMessage('Meta ne finish event bheja lekin phone/WABA IDs nahi mile. Signup dobara try karein ya Meta app configuration check karein.');
            } else if (message.event === 'CANCEL') {
                signupCodeRef.current = null; signupSessionRef.current = null;
                setSignupMessage('Signup cancel ho gaya. Aap dobara try kar sakte hain.');
            } else if (message.event === 'ERROR') {
                signupCodeRef.current = null; signupSessionRef.current = null;
                setSignupMessage(message.data?.error_message || 'Meta Embedded Signup mein error aaya.');
            }
        };
        window.addEventListener('message', onMessage);
        return () => window.removeEventListener('message', onMessage);
    }, [embeddedSignup.available, embeddedSignup.appId, embeddedSignup.graphVersion]);

    function finishEmbeddedSignup() {
        if (!signupCodeRef.current || !signupSessionRef.current || !/^\d{6}$/.test(signupPinRef.current)) return;
        const payload = { code: signupCodeRef.current, ...signupSessionRef.current, pin: signupPinRef.current };
        signupCodeRef.current = null;
        signupSessionRef.current = null;
        router.post('/business/whatsapp/embedded-signup', payload, {
            onStart: () => setSignupMessage('Meta account securely connect ho raha hai…'),
            onSuccess: () => { setSignupMessage('WhatsApp successfully connect ho gaya.'); setSignupPin(''); signupPinRef.current = ''; },
            onError: errors => setSignupMessage(errors.embedded_signup || errors.phone_number_id || errors.waba_id || 'Connection complete nahi ho saki. Dobara signup try karein.'),
            onFinish: () => { signupCodeRef.current = null; signupSessionRef.current = null; },
        });
    }

    function launchEmbeddedSignup() {
        if (!embeddedSignup.configId || !/^\d{6}$/.test(signupPinRef.current)) return;
        if (!window.FB) { setSignupMessage('Meta SDK abhi load ho raha hai. Kuch seconds baad dobara try karein.'); return; }
        signupCodeRef.current = null; signupSessionRef.current = null;
        setSignupMessage('Meta ka secure signup window khul raha hai…');
        window.FB.login(response => {
            if (response.authResponse?.code) { signupCodeRef.current = response.authResponse.code; finishEmbeddedSignup(); }
            else setSignupMessage('Meta ne authorization code return nahi kiya. Signup dobara try karein.');
        }, { config_id: embeddedSignup.configId, response_type: 'code', override_default_response_type: true, extras: { setup: {} } });
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { onSuccess: () => { reset(); setEditingId(null); } };
        if (editingId) put('/business/whatsapp/' + editingId, options);
        else post('/business/whatsapp', options);
    }

    function edit(connection: Connection) {
        setEditingId(connection.id);
        setData({
            phone_number_id: connection.phone_number_id,
            waba_id: connection.waba_id,
            display_phone_number: connection.display_phone_number ?? '',
            verified_name: connection.verified_name ?? '',
            access_token: '',
            status: connection.status === 'disabled' ? 'disabled' : 'pending',
        });
    }

    const field = 'mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-slate-900';
    return (
        <main className="min-h-screen bg-slate-50 px-6 py-10">
            <Head title="WhatsApp connections" />
            <div className="mx-auto max-w-5xl">
                <a href="/dashboard" className="text-sm text-blue-700 hover:underline">← Dashboard</a>
                <h1 className="mt-4 text-3xl font-bold text-slate-900">WhatsApp Cloud API connections</h1>
                <p className="mt-2 text-slate-600">Connect your Meta phone number using Embedded Signup or a business system-user access token. Tokens are encrypted at rest and never returned to this page.</p>
                <p className="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Connections remain pending until Meta confirms the phone number and its WABA membership.</p>
                {embeddedSignup.available && (
                    <section className="mt-8 rounded-2xl border border-blue-200 bg-white p-6 shadow-sm">
                        <h2 className="text-lg font-semibold text-slate-900">Connect with Meta Embedded Signup</h2>
                        <p className="mt-1 text-sm text-slate-600">Meta ke secure flow se apna WhatsApp Business Account connect karein. Aapko WABA ID, Phone Number ID ya access token manually enter nahi karna padega.</p>
                        <p className="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">Meta App Dashboard par WhatsApp Business Account webhook ka <strong>account_update</strong> field subscribe hona chahiye. Facebook Login for Business mein v4 WhatsApp Embedded Signup configuration, HTTPS allowed domain/redirect URI aur required Tech Provider access bhi set karein.</p>
                        <label className="mt-4 block max-w-sm text-sm font-medium text-slate-700">Choose a new six-digit WhatsApp two-step verification PIN
                            <input inputMode="numeric" autoComplete="off" maxLength={6} className={field} value={signupPin} onChange={event => { const value = event.target.value.replace(/\D/g, '').slice(0, 6); setSignupPin(value); signupPinRef.current = value; }} placeholder="6 digits" />
                        </label>
                        <p className="mt-2 text-xs text-slate-500">Yeh PIN Meta ko Cloud API registration ke liye bheja jayega; Junction WA isay save nahi karta. Apna ATM/banking PIN reuse na karein.</p>
                        <button type="button" disabled={!/^\d{6}$/.test(signupPin)} onClick={launchEmbeddedSignup} className="mt-4 rounded-lg bg-blue-700 px-5 py-2.5 font-semibold text-white disabled:opacity-50">Continue with Facebook</button>
                        {signupMessage && <p role="status" className="mt-3 text-sm text-slate-700">{signupMessage}</p>}
                    </section>
                )}
                {!embeddedSignup.available && (
                    <p className="mt-8 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Meta Embedded Signup abhi configure nahi hai. META_APP_ID, META_APP_SECRET aur META_EMBEDDED_SIGNUP_CONFIG_ID set karein; manual connection setup neeche available hai.</p>
                )}
                <form onSubmit={submit} className="mt-8 grid gap-4 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:grid-cols-2">
                    <FormErrorSummary errors={errors} />
                    <label className="text-sm font-medium text-slate-700">Phone Number ID<input className={field} value={data.phone_number_id} onChange={e => setData('phone_number_id', e.target.value)} required maxLength={64} />{errors.phone_number_id && <span className="text-red-600">{errors.phone_number_id}</span>}</label>
                    <label className="text-sm font-medium text-slate-700">WhatsApp Business Account ID<input className={field} value={data.waba_id} onChange={e => setData('waba_id', e.target.value)} required maxLength={64} />{errors.waba_id && <span className="text-red-600">{errors.waba_id}</span>}</label>
                    <label className="text-sm font-medium text-slate-700">Display phone number<input className={field} value={data.display_phone_number} onChange={e => setData('display_phone_number', e.target.value)} maxLength={32} /></label>
                    <label className="text-sm font-medium text-slate-700">Business name (unverified until Meta checks it)<input className={field} value={data.verified_name} onChange={e => setData('verified_name', e.target.value)} maxLength={160} /></label>
                    <label className="text-sm font-medium text-slate-700 sm:col-span-2">Access token<input type="password" autoComplete="new-password" className={field} value={data.access_token} onChange={e => setData('access_token', e.target.value)} required={!editingId} placeholder={editingId ? 'Leave blank to keep the existing encrypted token' : 'Paste Meta business system-user access token'} />{errors.access_token && <span className="text-red-600">{errors.access_token}</span>}</label>
                    {editingId && <label className="text-sm font-medium text-slate-700">Connection state<select className={field} value={data.status} onChange={e => setData('status', e.target.value as ConnectionForm['status'])}><option value="pending">Pending</option><option value="disabled">Disabled</option></select></label>}
                    <div className="flex gap-2 sm:col-span-2"><button disabled={processing} className="rounded-lg bg-blue-700 px-5 py-2.5 font-semibold text-white disabled:opacity-50">{editingId ? 'Update connection' : 'Save connection'}</button>{editingId && <button type="button" onClick={() => { reset(); setEditingId(null); }} className="rounded-lg border border-slate-300 px-4 py-2.5 text-slate-700">Cancel edit</button>}</div>
                </form>
                <section className="mt-8 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <h2 className="text-lg font-semibold text-slate-900">Configured phone numbers</h2>
                    <p className="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Connection active hone ka matlab phone registration aur API access verify ho gaya hai. Live messaging shuru karne se pehle business ko apne WhatsApp Manager mein apna payment method add karna hoga. Meta messaging charges business ke apne WABA/payment arrangement se hi bill honge.</p>
                    {connections.length === 0 ? <p className="mt-4 text-sm text-slate-500">No WhatsApp connections configured.</p> : <ul className="mt-4 divide-y divide-slate-100">
                        {connections.map(connection => <li key={connection.id} className="flex flex-wrap items-center justify-between gap-3 py-4">
                            <div><p className="font-semibold text-slate-800">{connection.display_phone_number || connection.phone_number_id} <span className="text-sm font-normal text-slate-500">· {connection.status}</span></p><p className="text-sm text-slate-500">Phone ID: {connection.phone_number_id} · WABA: {connection.waba_id}</p>{connection.verified_name && <p className="text-sm text-slate-600">{connection.verified_name}</p>}{connection.access_token_expires_at && <p className="text-xs text-slate-500">Business token expires: {new Date(connection.access_token_expires_at).toLocaleDateString()}</p>}{connection.token_refresh_failed_at && <p className="text-xs font-medium text-amber-700">Automatic token refresh failed. Check Meta permissions and reconnect before expiry.</p>}{connection.meta_account_attention && <p role="alert" className="mt-1 max-w-xl text-xs font-semibold text-red-700">Meta account event: {connection.meta_account_event}. Automated WhatsApp sending is paused. Review the WABA in Meta Business Manager, then edit this connection to Pending and verify it again. Reconnection events do not automatically reactivate sending.</p>}</div>
                            <div className="flex gap-2">{connection.status === 'pending' && <button type="button" onClick={() => router.post('/business/whatsapp/' + connection.id + '/verify')} className="rounded-lg border border-blue-200 px-3 py-2 text-sm text-blue-700">Verify with Meta</button>}{connection.status === 'active' && <button type="button" onClick={() => router.post('/business/whatsapp/' + connection.id + '/templates/sync')} className="rounded-lg border border-emerald-200 px-3 py-2 text-sm text-emerald-700">Sync templates</button>}<button type="button" onClick={() => edit(connection)} className="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700">Edit</button><button type="button" onClick={() => router.delete('/business/whatsapp/' + connection.id)} className="rounded-lg border border-red-200 px-3 py-2 text-sm text-red-700">Remove</button></div>
                        </li>)}
                    </ul>}
                </section>

                <section className="mt-8 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <h2 className="text-lg font-semibold text-slate-900">Meta message templates</h2>
                    <p className="mt-1 text-sm text-slate-500">Template status is synchronized from Meta. Only templates approved by Meta can be used for business-initiated messages outside the 24-hour customer-service window.</p>
                    {templates.length === 0 ? <p className="mt-4 text-sm text-slate-500">No templates synchronized yet. Verify a connection, then select Sync templates.</p> : <div className="mt-4 overflow-x-auto"><table className="w-full text-left text-sm"><thead><tr className="border-b text-slate-500"><th className="py-2 pr-4">Template</th><th className="py-2 pr-4">Language</th><th className="py-2 pr-4">Category</th><th className="py-2">Meta status</th></tr></thead><tbody>{templates.map(template => <tr key={template.id} className="border-b border-slate-100"><td className="py-3 pr-4 font-medium text-slate-800">{template.name}</td><td className="py-3 pr-4">{template.language}</td><td className="py-3 pr-4">{template.category ?? '—'}</td><td className="py-3">{template.status}</td></tr>)}</tbody></table></div>}
                </section>
            </div>
        </main>
    );
}
