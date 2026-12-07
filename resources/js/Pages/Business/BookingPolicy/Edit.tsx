import FormErrorSummary from '../../../Components/FormErrorSummary';
import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';

type Policy = {
    minimum_notice_minutes: number;
    booking_horizon_days: number;
    slot_interval_minutes: number;
    hold_minutes: number;
    restaurant_reservation_duration_minutes: number;
};
type Props = { policy: Policy; isRestaurant: boolean };

export default function BookingPolicyEdit() {
    const { policy, isRestaurant } = usePage<Props>().props;
    const { data, setData, put, processing, errors } = useForm(policy);

    function submit(event: FormEvent) {
        event.preventDefault();
        put('/business/appointments/policy');
    }

    const field = 'mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-slate-900';
    const numberField = (label: string, key: keyof Policy, min: number, max: number, help: string) => (
        <label className="block text-sm font-medium text-slate-800">
            {label}
            <input className={field} type="number" min={min} max={max} step="1" value={data[key]} onChange={event => setData(key, Number(event.target.value))} />
            <span className="mt-1 block text-xs font-normal text-slate-500">{help}</span>
            {errors[key] && <span className="mt-1 block text-sm font-normal text-red-700">{errors[key]}</span>}
        </label>
    );

    return (
        <main className="min-h-screen bg-slate-50 px-5 py-8 text-slate-900 sm:px-8">
            <Head title="Booking policy" />
            <div className="mx-auto max-w-3xl">
                <a href={isRestaurant ? '/business/restaurant-tables' : '/dashboard'} className="text-sm text-blue-700 hover:underline">← {isRestaurant ? 'Restaurant tables' : 'Dashboard'}</a>
                <h1 className="mt-4 text-3xl font-bold">Booking policy</h1>
                <p className="mt-2 text-slate-600">Configure booking notice, booking horizon, slot spacing and temporary hold duration for this workspace.</p>
                <form onSubmit={submit} className="mt-7 space-y-6 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <FormErrorSummary errors={errors} />
                    <div className="grid gap-5 sm:grid-cols-2">
                        {numberField('Minimum booking notice (minutes)', 'minimum_notice_minutes', 0, 10080, 'How far ahead a customer must book.')}
                        {numberField('Booking horizon (days)', 'booking_horizon_days', 1, 365, 'How many days into the future customers can book.')}
                        {numberField('Slot interval (minutes)', 'slot_interval_minutes', 5, 60, 'Must be a multiple of five minutes.')}
                        {numberField('Temporary hold duration (minutes)', 'hold_minutes', 1, 60, 'How long an unconfirmed booking holds capacity.')}
                    </div>
                    {isRestaurant && (
                        <section className="border-t border-slate-200 pt-5">
                            <h2 className="text-lg font-semibold">Restaurant seating</h2>
                            <p className="mt-1 text-sm text-slate-600">The default table seating duration is used when a customer does not choose a different duration. Existing reservations keep their saved start and end times.</p>
                            <div className="mt-4 max-w-sm">
                                {numberField('Default table seating duration (minutes)', 'restaurant_reservation_duration_minutes', 30, 360, 'Allowed range: 30–360 minutes. Default: 90 minutes.')}
                            </div>
                        </section>
                    )}
                    <div className="flex justify-end border-t border-slate-200 pt-5">
                        <button disabled={processing} className="rounded-lg bg-blue-700 px-5 py-2.5 font-semibold text-white disabled:opacity-50">{processing ? 'Saving…' : 'Save booking policy'}</button>
                    </div>
                </form>
            </div>
        </main>
    );
}
