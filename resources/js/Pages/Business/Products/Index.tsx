import { Head, router, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';

type Modifier = { name: string; price_delta: string };
type ProductVariant = { id?: string; name: string; price_amount: string; active: boolean };
type Product = { id: string; sku: string | null; name: string; category: string | null; description: string | null; price_amount: string; currency: string; track_inventory: boolean; stock_quantity: number | null; low_stock_threshold: number; active: boolean; modifiers: Modifier[]; allergen_notes: string | null; variants: ProductVariant[] };
type Props = { products: Product[] };
type FormData = Omit<Product, 'id' | 'price_amount' | 'stock_quantity'> & { price_amount: string; stock_quantity: number | null };
const initial: FormData = { sku: '', name: '', category: '', description: '', price_amount: '0.00', currency: 'PKR', track_inventory: false, stock_quantity: null, low_stock_threshold: 0, active: true, modifiers: [], allergen_notes: '', variants: [] };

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
        setData({ sku: product.sku ?? '', name: product.name, category: product.category ?? '', description: product.description ?? '', price_amount: product.price_amount, currency: product.currency, track_inventory: product.track_inventory, stock_quantity: product.stock_quantity, low_stock_threshold: product.low_stock_threshold, active: product.active, modifiers: (product.modifiers ?? []).map(m => ({ name: m.name, price_delta: String(m.price_delta) })), allergen_notes: product.allergen_notes ?? '', variants: (product.variants ?? []).map(v => ({ id: v.id, name: v.name, price_amount: String(v.price_amount), active: v.active })) });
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
            <label className="text-sm font-medium sm:col-span-2">Allergen information / kitchen notes<textarea className={field} value={data.allergen_notes ?? ''} onChange={e=>setData('allergen_notes',e.target.value)} maxLength={500} rows={2} placeholder="e.g. Contains dairy and wheat; shared kitchen handles nuts." /><span className="text-xs font-normal text-slate-500">Customer-facing information only. Staff must verify ingredients and cross-contact before confirming allergy safety.</span>{errors.allergen_notes && <span className="text-red-600">{errors.allergen_notes}</span>}</label>
            <fieldset className="rounded-xl border border-slate-200 p-4 sm:col-span-2 lg:col-span-3"><legend className="px-1 text-sm font-semibold">Product variants (sizes / colours / options)</legend><p className="mb-3 text-xs text-slate-600">Add options with their own prices, e.g. Small, Medium, Large or Red, Blue. Stock tracking is currently shared at the parent product level, not per variant.</p>
                {data.variants.map((variant, index) => <div key={variant.id ?? index} className="mb-3 grid gap-2 rounded-lg bg-slate-50 p-3 sm:grid-cols-[1fr_180px_auto_auto]"><label className="text-xs">Variant name<input className={field} value={variant.name} maxLength={80} onChange={e=>setData('variants',data.variants.map((v,i)=>i===index?{...v,name:e.target.value}:v))} /></label><label className="text-xs">Variant price<input type="number" min="0" step="0.01" className={field} value={variant.price_amount} onChange={e=>setData('variants',data.variants.map((v,i)=>i===index?{...v,price_amount:e.target.value}:v))} /></label><label className="flex items-center gap-2 self-end pb-2 text-xs"><input type="checkbox" checked={variant.active} onChange={e=>setData('variants',data.variants.map((v,i)=>i===index?{...v,active:e.target.checked}:v))} /> Active</label><button type="button" className="self-end rounded-lg border px-3 py-2 text-sm" onClick={()=>setData('variants',data.variants.filter((_,i)=>i!==index))}>Remove</button></div>)}
                {data.variants.length < 30 && <button type="button" className="rounded-lg border px-3 py-2 text-sm" onClick={()=>setData('variants',[...data.variants,{name:'',price_amount:data.price_amount,active:true}])}>Add variant</button>}
                {(errors as Record<string, string>)['variants'] && <p className="text-sm text-red-600">{(errors as Record<string, string>)['variants']}</p>}
            </fieldset>
            <fieldset className="rounded-xl border border-slate-200 p-4 sm:col-span-2 lg:col-span-3"><legend className="px-1 text-sm font-semibold">Optional menu add-ons / modifiers</legend><p className="mb-3 text-xs text-slate-600">Examples: Extra cheese, large size, add sauce. Additional price is added per item.</p>
                {data.modifiers.map((modifier, index) => <div key={index} className="mb-2 grid gap-2 sm:grid-cols-[1fr_180px_auto]"><label className="text-xs">Option name<input className={field} value={modifier.name} maxLength={80} onChange={e=>setData('modifiers', data.modifiers.map((m,i)=>i===index?{...m,name:e.target.value}:m))} /></label><label className="text-xs">Extra price<input type="number" min="0" step="0.01" className={field} value={modifier.price_delta} onChange={e=>setData('modifiers', data.modifiers.map((m,i)=>i===index?{...m,price_delta:e.target.value}:m))} /></label><button type="button" className="self-end rounded-lg border px-3 py-2 text-sm" onClick={()=>setData('modifiers',data.modifiers.filter((_,i)=>i!==index))}>Remove</button></div>)}
                {data.modifiers.length < 12 && <button type="button" className="rounded-lg border px-3 py-2 text-sm" onClick={()=>setData('modifiers',[...data.modifiers,{name:'',price_delta:'0.00'}])}>Add option</button>}
                {errors.modifiers && <p className="text-sm text-red-600">{errors.modifiers}</p>}
            </fieldset>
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
