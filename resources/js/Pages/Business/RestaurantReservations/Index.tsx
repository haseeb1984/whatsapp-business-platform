import { Head, router, usePage } from '@inertiajs/react';

type Reservation = {
    id: string;
    customer: string | null;
    table: string | null;
    party_size: number;
    starts_at: string;
    ends_at: string;
    status: 'pending_confirmation' | 'confirmed' | 'cancelled' | 'expired' | string;
    hold_expires_at: string | null;
    source: string;
    note: string | null;
    notification_status: string | null;
    notification_reason: string | null;
};
type Props = { reservations: Reservation[]; timezone: string };

export default function RestaurantReservationsIndex() {
    const { reservations, timezone } = usePage<Props>().props;

    function act(id: string, action: 'confirm' | 'cancel') {
        const message = action === 'confirm'
            ? 'Confirm this restaurant reservation?'
            : 'Cancel this restaurant reservation?';
        if (window.confirm(message)) {
            router.post('/business/restaurant-reservations/' + id + '/' + action);
        }
    }

    return (
        <main className="min-h-screen bg-slate-50 px-5 py-8 text-slate-900 sm:px-8">
            <Head title="Restaurant reservations" />
            <div className="mx-auto max-w-6xl">
                <a href="/dashboard" className="text-sm text-blue-700 hover:underline">← Dashboard</a>
                <header className="mt-4">
                    <h1 className="text-3xl font-bold">Restaurant reservations</h1>
                    <p className="mt-2 text-slate-600">Review table requests and confirm only after checking the party, assigned table and requested time. Times shown in {timezone}.</p>
                </header>

                <section className="mt-7 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <h2 className="text-xl font-semibold">Reservation requests</h2>
                    {reservations.length === 0 ? (
                        <p className="mt-5 rounded-lg bg-slate-50 p-5 text-sm text-slate-600">No reservations have been requested yet.</p>
                    ) : (
                        <div className="mt-4 divide-y divide-slate-100">
                            {reservations.map(reservation => (
                                <article key={reservation.id} className="py-5">
                                    <div className="flex flex-wrap items-start justify-between gap-4">
                                        <div className="min-w-0">
                                            <h3 className="font-semibold">{reservation.customer || 'WhatsApp customer'} · {reservation.party_size} {reservation.party_size === 1 ? 'guest' : 'guests'}</h3>
                                            <p className="mt-1 text-sm text-slate-700">{reservation.starts_at}–{reservation.ends_at} · {reservation.table || 'Table unassigned'}</p>
                                            <p className="mt-1 text-xs text-slate-500">Source: {reservation.source} · Status: {reservation.status.replaceAll('_', ' ')}{reservation.status === 'pending_confirmation' && reservation.hold_expires_at ? ' · Hold expires ' + reservation.hold_expires_at : ''}</p>
                                            {reservation.note && <p className="mt-2 text-sm text-slate-600">Note: {reservation.note}</p>}
                                            {reservation.notification_status && <p className="mt-2 text-xs text-slate-600">Customer notification: {reservation.notification_status.replaceAll('_', ' ')}{reservation.notification_reason ? ' · ' + reservation.notification_reason.replaceAll('_', ' ') : ''}</p>}
                                        </div>
                                        <div className="flex shrink-0 gap-2">
                                            {reservation.status === 'pending_confirmation' && (
                                                <button type="button" onClick={() => act(reservation.id, 'confirm')} className="rounded-lg bg-blue-700 px-3 py-2 text-sm font-semibold text-white hover:bg-blue-800">Confirm</button>
                                            )}
                                            {!['cancelled', 'expired'].includes(reservation.status) && (
                                                <button type="button" onClick={() => act(reservation.id, 'cancel')} className="rounded-lg border border-red-200 px-3 py-2 text-sm text-red-700 hover:bg-red-50">Cancel</button>
                                            )}
                                        </div>
                                    </div>
                                </article>
                            ))}
                        </div>
                    )}
                </section>
            </div>
        </main>
    );
}
