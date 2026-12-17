import FormErrorSummary from '../../../Components/FormErrorSummary';
import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';

type Interval = { opens_at: string; closes_at: string };
type Day = { weekday: number; label: string; is_closed: boolean; intervals: Interval[] };
type Props = { staff: { id: string; name: string }; days: Day[] };

export default function StaffWorkingHours() {
    const { staff, days } = usePage<Props>().props;
    const { data, setData, put, processing, errors } = useForm({ days });

    function updateDay(index: number, update: Partial<Day>) {
        setData('days', data.days.map((day, current) => current === index ? { ...day, ...update } : day));
    }
    function updateInterval(dayIndex: number, intervalIndex: number, field: keyof Interval, value: string) {
        const day = data.days[dayIndex];
        updateDay(dayIndex, { intervals: day.intervals.map((interval, current) => current === intervalIndex ? { ...interval, [field]: value } : interval) });
    }
    function submit(event: FormEvent) {
        event.preventDefault();
        put('/business/staff/' + staff.id + '/hours');
    }

    const inputClass = 'rounded-lg border border-slate-300 px-3 py-2 text-slate-900';
    return (
        <main className="min-h-screen bg-slate-50 px-6 py-10">
            <Head title="Staff working hours" />
            <div className="mx-auto max-w-4xl">
                <a href="/business/staff" className="text-sm text-blue-700 hover:underline">← Staff management</a>
                <h1 className="mt-4 text-3xl font-bold text-slate-900">{staff.name} · Working hours</h1>
                <p className="mt-2 text-slate-600">Set one or more regular working intervals per weekday. These are intersected with business opening hours. Split shifts and overnight intervals such as 22:00–02:00 are supported.</p>
                <form onSubmit={submit} className="mt-8 space-y-4 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <FormErrorSummary errors={errors} />
                    {data.days.map((day, dayIndex) => (
                        <section key={day.weekday} className="border-b border-slate-100 pb-4">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <h2 className="font-semibold text-slate-800">{day.label}</h2>
                                <label className="flex items-center gap-2 text-sm text-slate-700">
                                    <input type="checkbox" checked={day.is_closed} onChange={event => updateDay(dayIndex, { is_closed: event.target.checked, intervals: event.target.checked ? [] : (day.intervals.length ? day.intervals : [{ opens_at: '09:00', closes_at: '17:00' }]) })} /> Closed
                                </label>
                            </div>
                            {!day.is_closed && <div className="mt-3 space-y-3">
                                {day.intervals.map((interval, intervalIndex) => (
                                    <div key={intervalIndex} className="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                                        <label className="text-sm text-slate-600">Opens
                                            <input aria-label={day.label + ' interval ' + (intervalIndex + 1) + ' opening time'} type="time" className={inputClass + ' mt-1 block w-full'} value={interval.opens_at} onChange={event => updateInterval(dayIndex, intervalIndex, 'opens_at', event.target.value)} />
                                        </label>
                                        <label className="text-sm text-slate-600">Closes
                                            <input aria-label={day.label + ' interval ' + (intervalIndex + 1) + ' closing time'} type="time" className={inputClass + ' mt-1 block w-full'} value={interval.closes_at} onChange={event => updateInterval(dayIndex, intervalIndex, 'closes_at', event.target.value)} />
                                        </label>
                                        <button type="button" aria-label={"Remove interval " + (intervalIndex + 1) + " for " + day.label} onClick={() => updateDay(dayIndex, { intervals: day.intervals.filter((_, current) => current !== intervalIndex) })} className="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700">Remove</button>
                                    </div>
                                ))}
                                <button type="button" disabled={day.intervals.length >= 8} onClick={() => updateDay(dayIndex, { intervals: [...day.intervals, { opens_at: '09:00', closes_at: '17:00' }] })} className="rounded-lg border border-blue-300 px-3 py-2 text-sm font-medium text-blue-700 disabled:opacity-50">Add interval</button>
                                {errors['days.' + dayIndex + '.intervals'] && <p className="text-sm text-red-600">{errors['days.' + dayIndex + '.intervals']}</p>}
                            </div>}
                            {day.intervals.map((_, intervalIndex) => (
                                <div key={'errors-' + intervalIndex}>
                                    {errors['days.' + dayIndex + '.intervals.' + intervalIndex + '.opens_at'] && <p className="mt-1 text-sm text-red-600">{errors['days.' + dayIndex + '.intervals.' + intervalIndex + '.opens_at']}</p>}
                                    {errors['days.' + dayIndex + '.intervals.' + intervalIndex + '.closes_at'] && <p className="mt-1 text-sm text-red-600">{errors['days.' + dayIndex + '.intervals.' + intervalIndex + '.closes_at']}</p>}
                                </div>
                            ))}
                        </section>
                    ))}
                    {errors.days && <p className="text-sm text-red-600">{errors.days}</p>}
                    <div className="flex justify-end"><button disabled={processing} className="rounded-lg bg-blue-700 px-5 py-2.5 font-semibold text-white disabled:opacity-50">{processing ? 'Saving…' : 'Save working hours'}</button></div>
                </form>
            </div>
        </main>
    );
}
