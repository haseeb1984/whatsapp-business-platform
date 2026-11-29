import { Head, router, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';

type Product = { id: string; sku: string | null; name: string; category: string | null; description: string | null; price_amount: string; currency: string; track_inventory: boolean; stock_quantity: number | null; low_stock_threshold: number; active: boolean };
type Props = { products: Product[] };
type FormData = Omit<Product, 'id' | 'price_amount' | 'stock_quantity'> & { price_amount: string; stock_quantity: number | null };
const initial: FormData = { sku: '', name: '', category: '', description: '', price_amount: '0.00', currency: 'PKR', track_inventory: false, stock_quantity: null, low_stock_threshold: 0, active: true };

export default function ProductsIndex() {
    const { products } = usePage<Props>().props;
    const { data, setData, post, put, processing, errors, reset } = useForm<FormData>(initial);
    const [editingId, setEditingId] = useState<string | null>(null);
    function submit(event: FormEvent) {
        event.preventDefault();
        const options = { onSuccess: () => { reset(); setEditingId(null); } };
        if (editingId) put('/business/products/' + editingId, options); else post('/business/products', options);
    }
    function edit(product: Product) {
        setEditingId(product.id);
        setData({ sku: product.sku ?? '', name: product.name, category: product.category ?? '', description: product.description ?? '', price_amount: product.price_amount, currency: product.currency, track_inventory: product.track_inventory, stock_quantity: product.stock_quantity, low_stock_threshold: product.low_stock_threshold, active: product.active });
    }
    const field = 'mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-slate-900';
    return <main className="min-h-screen bg-slate-50 px-5 py-8 text-slate-900 sm:px-8"><Head title="Products & inventory" /><div className="mx-auto max-w-6xl">
        <a href="/dashboard" className="text-sm text-blue-700 hover:underline">← Dashboard</a>
        <header className="mt-4"><h1 className="text-3xl font-bold">Products & inventory</h1><p className="mt-2 text-slate-600">Manage the products your business can offer in WhatsApp conversations and orders.</p></header>
        <form onSubmit={submit} className="mt-7 grid gap-4 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:grid-cols-2 lg:grid-cols-3">
            <label className="text-sm font-medium">Product name<input className={field} value={data.name} onChange={e=>setData('name',e.target.value)} maxLength={160} required />{errors.name && <span className="text-red-600">{errors.name}</span>}</label>
            <label className="text-sm font-medium">SKU (optional)<input className={field} value={data.sku ?? ''} onChange={e=>setData('sku',e.target.value)} maxLength={80} />{errors.sku && <span className="text-red-600">{errors.sku}</span>}</label>
            <label className="text-sm font-medium">Category<input className={field} value={data.category ?? ''} onChange={e=>setData('category',e.target.value)} maxLength={120} /></label>
            <label className="text-sm font-medium">Price<input type="number" min="0" step="0.01" className={field} value={data.price_amount} onChange={e=>setData('price_amount',e.target.value)} required />{errors.price_amount && <span className="text-red-600">{errors.price_amount}</span>}</label>
            <label className="text-sm font-medium">Currency<input className={field} value={data.currency} onChange={e=>setData('currency',e.target.value.toUpperCase())} maxLength={3} required /></label>
            <label className="text-sm font-medium">Description<input className={field} value={data.description ?? ''} onChange={e=>setData('description',e.target.value)} maxLength={5000} /></label>
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={data.track_inventory} onChange={e=>setData('track_inventory',e.target.checked)} /> Track stock quantity</label>
            {data.track_inventory && <><label className="text-sm font-medium">Stock quantity<input type="number" min="0" className={field} value={data.stock_quantity ?? 0} onChange={e=>setData('stock_quantity',Number(e.target.value))} required /></label><label className="text-sm font-medium">Low-stock alert threshold<input type="number" min="0" className={field} value={data.low_stock_threshold} onChange={e=>setData('low_stock_threshold',Number(e.target.value))} /></label></>}
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={data.active} onChange={e=>setData('active',e.target.checked)} /> Active and available</label>
            <div className="flex gap-2 sm:col-span-2 lg:col-span-3"><button disabled={processing} className="rounded-lg bg-blue-700 px-5 py-2.5 font-semibold text-white disabled:opacity-50">{editingId ? 'Update product' : 'Add product'}</button>{editingId && <button type="button" onClick={()=>{reset();setEditingId(null);}} className="rounded-lg border px-4 py-2.5">Cancel</button>}</div>
        </form>
        <section className="mt-7 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><div className="border-b p-5"><h2 className="font-semibold">Product catalogue <span className="text-sm font-normal text-slate-500">· {products.length}</span></h2></div>
            {products.length === 0 ? <p className="p-6 text-sm text-slate-500">No products yet. Add your first product above.</p> : <div className="divide-y">{products.map(p=><div key={p.id} className="flex flex-wrap items-center justify-between gap-4 p-5"><div className="min-w-0"><p className="font-semibold">{p.name} <span className="text-sm font-normal text-slate-500">{p.sku ? '· '+p.sku : ''}</span></p><p className="mt-1 text-sm text-slate-600">{p.category || 'Uncategorised'} · {p.price_amount} {p.currency} · {p.active ? 'Active' : 'Inactive'}</p><p className="text-xs text-slate-500">{p.track_inventory ? 'Stock: '+p.stock_quantity+' · Low stock at '+p.low_stock_threshold : 'Inventory not tracked'}</p>{p.description && <p className="mt-1 text-sm text-slate-500">{p.description}</p>}</div><div className="flex gap-2"><button onClick={()=>edit(p)} className="rounded-lg border px-3 py-2 text-sm">Edit</button><button onClick={()=>{if(confirm('Remove this product?')) router.delete('/business/products/'+p.id);}} className="rounded-lg border border-red-200 px-3 py-2 text-sm text-red-700">Remove</button></div></div>)}</div>}
        </section>
    </div></main>;
}
