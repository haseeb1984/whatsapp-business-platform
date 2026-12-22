import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';

type RestaurantTable = { id: string; name: string; capacity: number; active: boolean };
type Props = { tables: RestaurantTable[] };

export default function RestaurantTablesIndex() {
    const { tables } = usePage<Props>().props;
    const [editingId, setEditingId] = useState<string | null>(null);
    const { data, setData, post, put, delete: destroy, processing, errors, reset } = useForm({
        name: '',
        capacity: 2,
        active: true,
    });

    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { onSuccess: () => { reset(); setEditingId(null); } };
        if (editingId) put('/business/restaurant-tables/' + editingId, options);
        else post('/business/restaurant-tables', options);
    }

    function edit(table: RestaurantTable) {
        setEditingId(table.id);
        setData({ name: table.name, capacity: table.capacity, active: table.active });
    }

    function remove(table: RestaurantTable) {
        if (window.confirm('Remove ' + table.name + '?')) {
            destroy('/business/restaurant-tables/' + table.id);
            if (editingId === table.id) { reset(); setEditingId(null); }
        }
    }

    const field = 'mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-slate-900';
    return (
        <main className="min-h-screen bg-slate-50 px-5 py-8 text-slate-900 sm:px-8">
            <Head title="Restaurant tables & seating" />
            <div className="mx-auto max-w-5xl">
                <a href="/dashboard" className="text-sm text-blue-700 hover:underline">← Dashboard</a>
                <header className="mt-4 flex flex-wrap items-start justify-between gap-4">
                    <h1 className="text-3xl font-bold">Restaurant tables & seating</h1>
                    <div><p className="mt-2 text-slate-600">Configure each table and its maximum seating capacity. Inactive tables will not be offered for future reservations.</p></div>
                    <a href="/business/appointments/policy" className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-100">Booking policy & seating duration</a>
                </header>

                <form onSubmit={submit} className="mt-7 grid gap-4 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:grid-cols-3 sm:items-end">
                    <label className="text-sm font-medium">Table name / number
                        <input className={field} value={data.name} onChange={e => setData('name', e.target.value)} maxLength={80} required placeholder="e.g. Table 1 or Patio A" />
                        {errors.name && <span className="text-sm text-red-600">{errors.name}</span>}
                    </label>
                    <label className="text-sm font-medium">Maximum seats
                        <input className={field} type="number" min="1" max="50" step="1" value={data.capacity} onChange={e => setData('capacity', Number(e.target.value))} required />
                        {errors.capacity && <span className="text-sm text-red-600">{errors.capacity}</span>}
                    </label>
                    <label className="flex items-center gap-2 pb-2 text-sm">
                        <input type="checkbox" checked={data.active} onChange={e => setData('active', e.target.checked)} />
                        Available for reservations
                    </label>
                    <div className="flex gap-2 sm:col-span-3">
                        <button disabled={processing} className="rounded-lg bg-blue-700 px-5 py-2.5 font-semibold text-white disabled:opacity-50">{processing ? 'Saving…' : editingId ? 'Save table' : 'Add table'}</button>
                        {editingId && <button type="button" onClick={() => { reset(); setEditingId(null); }} className="rounded-lg border border-slate-300 px-4 py-2.5">Cancel edit</button>}
                    </div>
                </form>

                <section className="mt-8 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <div className="flex items-center justify-between gap-3">
                        <h2 className="text-xl font-semibold">Configured tables</h2>
                        <span className="text-sm text-slate-500">{tables.length} total</span>
                    </div>
                    {tables.length === 0 ? <p className="mt-5 rounded-lg bg-slate-50 p-5 text-sm text-slate-600">No tables configured yet. Add your first table above.</p> : (
                        <div className="mt-4 divide-y divide-slate-100">
                            {tables.map(table => (
                                <article key={table.id} className="flex flex-wrap items-center justify-between gap-3 py-4">
                                    <div>
                                        <h3 className="font-semibold">{table.name}</h3>
                                        <p className="text-sm text-slate-600">{table.capacity} {table.capacity === 1 ? 'seat' : 'seats'} · {table.active ? 'Active' : 'Inactive'}</p>
                                    </div>
                                    <div className="flex gap-2">
                                        <button type="button" onClick={() => edit(table)} className="rounded-lg border border-slate-300 px-3 py-2 text-sm hover:bg-slate-50">Edit</button>
                                        <button type="button" onClick={() => remove(table)} className="rounded-lg border border-red-200 px-3 py-2 text-sm text-red-700 hover:bg-red-50">Remove</button>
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
