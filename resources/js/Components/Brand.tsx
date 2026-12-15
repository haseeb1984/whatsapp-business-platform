import type { HTMLAttributes } from 'react';

type BrandProps = HTMLAttributes<HTMLDivElement> & { compact?: boolean; light?: boolean };

export default function Brand({ compact = false, light = false, className = '', ...props }: BrandProps) {
    return (
        <div className={`inline-flex items-center gap-3 ${className}`} {...props}>
            <img src="/images/junction-wa-mark.svg" alt="" aria-hidden="true" className="h-11 w-11 shrink-0" />
            {!compact && <span className="flex flex-col leading-none">
                <span className={`text-2xl font-extrabold tracking-tight ${light ? 'text-white' : 'text-slate-950'}`}>Junction <span className="text-emerald-600">WA</span></span>
                <span className={`mt-1 text-xs font-medium tracking-wide ${light ? 'text-slate-300' : 'text-slate-500'}`}>Automate · Engage · Grow</span>
            </span>}
        </div>
    );
}
