import { Head, router, usePage } from '@inertiajs/react';
import Brand from '../Components/Brand';

type PageProps = {
    tenant: { id: string; name: string; timezone: string; business_type: string };
    current_user_role: 'business_admin' | 'staff';
    feature_access: Record<string, boolean>;
    ai_usage: { available: boolean; today_available: boolean; today_requests: number; today_tokens: number; daily_request_limit: number; attempts_30d: number; tokens_30d: number; failures_24h: number } | null;
    metrics: {
        customers: number;
        open_conversations: number;
        waiting_for_staff: number;
        upcoming_appointments: number;
        calendar_attention: number;
        active_services: number;
        active_products: number;
        orders: number;
        active_staff: number;
        pending_reminders: number;
    };
    integrations: { whatsapp: boolean; google_calendar: boolean };
    recent_conversations: {
        id: string;
        customer: string | null;
        automation_state: string;
        last_message: string;
        last_message_at: string | null;
    }[];
    upcoming_appointments: {
        id: string;
        customer: string | null;
        service: string;
        staff: string | null;
        starts_at: string;
        starts_at_label: string;
    }[];
};

const adminActions = [
    ['Business profile', '/business/profile'],
    ['Temporary support access', '/business/support-access'],
    ['Opening hours', '/business/hours'],
    ['Booking policy', '/business/appointments/policy'],
    ['Holidays', '/business/holidays'],
    ['Services & pricing', '/business/services'],
    ['Products & inventory', '/business/products'],
    ['Restaurant tables & seating', '/business/restaurant-tables'],
    ['Restaurant reservations', '/business/restaurant-reservations'],
    ['Orders', '/business/orders'],
    ['Staff & availability', '/business/staff'],
    ['FAQs & AI answers', '/business/faqs'],
    ['AI provider settings', '/business/integrations/ai'],
    ['Email / SMTP settings', '/business/integrations/email'],
    ['WhatsApp connection', '/business/whatsapp'],
    ['Google Calendar', '/business/calendar'],
];

export default function Dashboard() {
    const { tenant, current_user_role, feature_access, ai_usage, metrics, integrations, recent_conversations, upcoming_appointments } = usePage<PageProps>().props;
    const isAdmin = current_user_role === 'business_admin';
    const isRetail = tenant.business_type === 'retail';
    const isAppointmentBusiness = ['salon_beauty', 'professional_services', 'clinic'].includes(tenant.business_type);
    const canAppointments = feature_access.appointments === true;
    const canCommerce = feature_access.commerce === true;
    const visibleAdminActions = adminActions.filter(([label, href]) => {
        const feature = href.includes('/business/whatsapp') ? 'whatsapp' : href.includes('/business/appointments') ? 'appointments' : href.includes('/business/services') ? 'services' : href.includes('/business/products') || href.includes('/business/orders') ? 'commerce' : href.includes('/business/restaurant-') ? 'restaurant_operations' : href.includes('/business/staff') ? 'staff_scheduling' : href.includes('/business/faqs') ? 'faq_management' : href.includes('/business/integrations/ai') ? 'ai_assistant' : href.includes('/business/integrations/email') ? 'email_notifications' : href.includes('/business/calendar') ? 'google_calendar' : href.includes('/business/hours') || href.includes('/business/holidays') || href.includes('/business/profile') ? 'workspace_configuration' : null;
        if (feature && feature_access[feature] !== true) return false;
        if (isRetail) return !['Services & pricing', 'Staff & availability', 'Google Calendar', 'Restaurant tables & seating', 'Restaurant reservations', 'Booking policy'].includes(label);
        if (tenant.business_type === 'restaurant') return !['Services & pricing', 'Staff & availability', 'Google Calendar'].includes(label);
        if (tenant.business_type !== 'restaurant') return !['Restaurant tables & seating', 'Restaurant reservations'].includes(label);
        return !['Products & inventory', 'Orders'].includes(label);
    });
    const businessAdminActions = visibleAdminActions.map(([label, href]) => {
        if (tenant.business_type === 'restaurant' && label === 'Products & inventory') return ['Menu & availability', href];
        if (tenant.business_type === 'restaurant' && label === 'Orders') return ['Food orders', href];
        if (tenant.business_type === 'clinic' && label === 'Services & pricing') return ['Clinic services', href];
        if (tenant.business_type === 'clinic' && label === 'Staff & availability') return ['Practitioners & availability', href];
        return [label, href];
    });
    const cards = [
        ...(feature_access.shared_inbox ? [{ label: 'Open conversations', value: metrics.open_conversations, detail: metrics.waiting_for_staff + ' waiting for staff', href: '/conversations' }] : []),
        ...(isAppointmentBusiness && canAppointments ? [{ label: 'Upcoming appointments', value: metrics.upcoming_appointments, detail: 'Confirmed bookings', href: '/business/appointments' }] : []),
        ...(feature_access.shared_inbox ? [{ label: 'Customers', value: metrics.customers, detail: 'Known WhatsApp customers', href: '/conversations' }] : []),
        ...(isAppointmentBusiness && canAppointments ? [{ label: 'Pending reminders', value: metrics.pending_reminders, detail: 'Scheduled or awaiting send', href: '/business/appointments' }] : []),
        ...(isAppointmentBusiness && canAppointments ? [{ label: 'Calendar attention', value: metrics.calendar_attention, detail: 'Sync or reschedule needs confirmation', href: '/business/appointments' }] : []),
        ...(isAdmin ? [
            ...(isRetail || tenant.business_type === 'restaurant'
                ? (canCommerce ? [
                    { label: tenant.business_type === 'restaurant' ? 'Available menu items' : 'Active products', value: metrics.active_products, detail: tenant.business_type === 'restaurant' ? 'Items available to order' : 'Available in catalogue', href: '/business/products' },
                    { label: 'Orders', value: metrics.orders, detail: 'All customer orders', href: '/business/orders' },
                ] : [])
                : [
                    ...(feature_access.services ? [{ label: 'Active services', value: metrics.active_services, detail: 'Available for booking', href: '/business/services' }] : []),
                    ...(feature_access.staff_scheduling ? [{ label: 'Active staff', value: metrics.active_staff, detail: 'Available team members', href: '/business/staff' }] : []),
                ]),
        ] : []),
    ];

    return (
        <>
            <Head title="Business dashboard" />
            <main className="min-h-screen bg-slate-950 px-5 py-8 text-slate-100 sm:px-8">
                <div className="mx-auto max-w-6xl">
                    <header className="flex flex-wrap items-center justify-between gap-4 border-b border-white/10 pb-6">
                        <div>
                            <Brand light className="mb-4" />
                            <p className="text-xs font-semibold uppercase tracking-[0.22em] text-emerald-400">Junction Systems · Business workspace</p>
                            <h1 className="mt-2 text-3xl font-bold tracking-tight sm:text-4xl">{tenant.name}</h1>
                            <p className="mt-2 text-sm text-slate-400">Operational overview · Business timezone: {tenant.timezone}</p>
                        </div>
                        <div className="flex gap-2">
                            {feature_access.notifications && <a href="/business/notifications/inbox" className="rounded-lg border border-slate-700 px-3 py-2 text-sm text-slate-300 hover:bg-slate-800" >Notifications</a>}
                            {feature_access.notifications && <a href="/business/notifications" className="rounded-lg border border-slate-700 px-3 py-2 text-sm text-slate-300 hover:bg-slate-800">Notification preferences</a>}
                            <button onClick={() => router.get('/workspaces')} className="rounded-lg border border-slate-700 px-3 py-2 text-sm text-slate-300 hover:bg-slate-800">Switch workspace</button>
                            <button onClick={() => router.post('/logout')} className="rounded-lg border border-slate-700 px-3 py-2 text-sm text-slate-300 hover:bg-slate-800">Sign out</button>
                        </div>
                    </header>

                    {feature_access.business_analytics && <section className="mt-7 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {cards.map(card => <a key={card.label} href={card.href} className="rounded-2xl border border-slate-800 bg-slate-900 p-5 transition hover:border-slate-600">
                            <p className="text-sm text-slate-400">{card.label}</p>
                            <p className="mt-2 text-3xl font-bold tabular-nums">{card.value.toLocaleString()}</p>
                            <p className="mt-1 text-xs text-slate-500">{card.detail}</p>
                        </a>)}
                    </section>}

                    {isAdmin && feature_access.ai_assistant && feature_access.business_analytics && ai_usage?.available && <section className="mt-6 rounded-2xl border border-slate-800 bg-slate-900 p-5">
                        <div className="flex items-center justify-between gap-3"><div><h2 className="font-semibold">AI usage · Last 30 days</h2><p className="mt-1 text-xs text-slate-500">Groq request metadata for this workspace only</p></div><span className="text-xs text-slate-500">Privacy-safe totals</span></div>
                        <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                            <div className="rounded-xl border border-slate-800 bg-slate-950 p-4"><p className="text-sm text-slate-400">Requests today</p><p className="mt-2 text-2xl font-bold tabular-nums">{ai_usage.today_available ? ai_usage.today_requests.toLocaleString() : '—'}</p></div>
                            <div className="rounded-xl border border-slate-800 bg-slate-950 p-4"><p className="text-sm text-slate-400">Daily request cap</p><p className="mt-2 text-2xl font-bold tabular-nums">{ai_usage.daily_request_limit > 0 ? ai_usage.daily_request_limit.toLocaleString() : 'Disabled'}</p></div>
                            <div className="rounded-xl border border-slate-800 bg-slate-950 p-4"><p className="text-sm text-slate-400">AI attempts · 30d</p><p className="mt-2 text-2xl font-bold tabular-nums">{ai_usage.attempts_30d.toLocaleString()}</p></div>
                            <div className="rounded-xl border border-slate-800 bg-slate-950 p-4"><p className="text-sm text-slate-400">Tokens today</p><p className="mt-2 text-2xl font-bold tabular-nums">{ai_usage.today_available ? ai_usage.today_tokens.toLocaleString() : '—'}</p></div>
                            <div className="rounded-xl border border-slate-800 bg-slate-950 p-4"><p className="text-sm text-slate-400">Tokens · 30d</p><p className="mt-2 text-2xl font-bold tabular-nums">{ai_usage.tokens_30d.toLocaleString()}</p></div>
                            <div className="rounded-xl border border-slate-800 bg-slate-950 p-4"><p className="text-sm text-slate-400">Failed / limited · 24h</p><p className="mt-2 text-2xl font-bold tabular-nums">{ai_usage.failures_24h.toLocaleString()}</p></div>
                        </div>
                    </section>}

                    {isAdmin && <section className="mt-6 grid gap-4 md:grid-cols-2">
                        <div className="rounded-2xl border border-slate-800 bg-slate-900 p-5">
                            <div className="flex items-center justify-between gap-3"><h2 className="font-semibold">Integrations</h2><span className="text-xs text-slate-500">Current workspace</span></div>
                            <div className="mt-4 grid gap-3 sm:grid-cols-2">
                                {feature_access.whatsapp && <div className="rounded-xl border border-slate-800 bg-slate-950 p-4"><p className="text-sm text-slate-400">WhatsApp Cloud API</p><p className={integrations.whatsapp ? 'mt-2 text-sm font-semibold text-emerald-400' : 'mt-2 text-sm font-semibold text-amber-300'}>{integrations.whatsapp ? 'Connected and active' : 'Not connected'}</p><a href="/business/whatsapp" className="mt-2 inline-block text-xs text-emerald-300 hover:underline">Manage connection</a></div>}
                                {isAppointmentBusiness && feature_access.google_calendar && <div className="rounded-xl border border-slate-800 bg-slate-950 p-4"><p className="text-sm text-slate-400">Google Calendar</p><p className={integrations.google_calendar ? 'mt-2 text-sm font-semibold text-emerald-400' : 'mt-2 text-sm font-semibold text-amber-300'}>{integrations.google_calendar ? 'Connected' : 'Not connected'}</p><a href="/business/calendar" className="mt-2 inline-block text-xs text-emerald-300 hover:underline">Manage calendar</a></div>}
                            </div>
                        </div>
                        <div className="rounded-2xl border border-slate-800 bg-slate-900 p-5">
                            <h2 className="font-semibold">Quick actions</h2>
                            <div className="mt-4 flex flex-wrap gap-2">
                                {feature_access.shared_inbox && <a href="/conversations" className="rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-500">Open inbox</a>}
                                {isAppointmentBusiness && canAppointments && <a href="/business/appointments" className="rounded-lg border border-slate-700 px-3 py-2 text-sm text-slate-200 hover:bg-slate-800">Appointments</a> }
                                {isAdmin && visibleAdminActions.map(([label, href]) => <a key={href} href={href} className="rounded-lg border border-slate-700 px-3 py-2 text-sm text-slate-300 hover:bg-slate-800">{label}</a>)}
                            </div>
                        </div>
                    </section>}

                    <section className="mt-6 grid gap-4 lg:grid-cols-2">
                        {feature_access.shared_inbox && <div className="rounded-2xl border border-slate-800 bg-slate-900 p-5">
                            <div className="flex items-center justify-between"><h2 className="font-semibold">Recent conversations</h2><a href="/conversations" className="text-xs text-emerald-300 hover:underline">View inbox</a></div>
                            {recent_conversations.length === 0 ? <p className="mt-4 text-sm text-slate-500">No open conversations yet.</p> : <ul className="mt-3 divide-y divide-slate-800">
                                {recent_conversations.map(item => <li key={item.id}><a href={'/conversations/' + item.id} className="block py-3 hover:bg-slate-800/40"><div className="flex items-center justify-between gap-3"><p className="text-sm font-semibold text-slate-200">{item.customer || 'Customer'}</p><span className="text-xs text-slate-500">{item.last_message_at || '—'}</span></div><p className="mt-1 line-clamp-2 text-sm text-slate-400">{item.last_message}</p><p className="mt-1 text-[11px] text-emerald-300">{item.automation_state.replaceAll('_', ' ')}</p></a></li>)}
                            </ul>}
                        </div>}

                        {isAppointmentBusiness && canAppointments && <div className="rounded-2xl border border-slate-800 bg-slate-900 p-5">
                            <div className="flex items-center justify-between"><h2 className="font-semibold">Upcoming appointments</h2><a href="/business/appointments" className="text-xs text-emerald-300 hover:underline">View schedule</a></div>
                            {upcoming_appointments.length === 0 ? <p className="mt-4 text-sm text-slate-500">No upcoming confirmed appointments.</p> : <ul className="mt-3 divide-y divide-slate-800">
                                {upcoming_appointments.map(item => <li key={item.id} className="flex items-center justify-between gap-3 py-3"><div className="min-w-0"><p className="truncate text-sm font-semibold text-slate-200">{item.customer || 'Customer'}</p><p className="mt-1 truncate text-xs text-slate-400">{item.service} · {item.staff || 'Staff unassigned'}</p></div><span className="whitespace-nowrap rounded-lg bg-slate-950 px-3 py-2 text-xs text-slate-300">{item.starts_at_label}</span></li>)}
                            </ul>}
                        </div>}
                    </section>
                    <footer className="mt-8 border-t border-slate-800 pt-4 text-xs text-slate-500">Role: {current_user_role.replace('_', ' ')} · Workspace data is isolated to this business.</footer>
                </div>
            </main>
        </>
    );
}
