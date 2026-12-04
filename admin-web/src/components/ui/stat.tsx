import type { LucideIcon } from 'lucide-react';
import { Link } from 'react-router-dom';
import { ArrowUpRight } from 'lucide-react';
import { cn } from '@/lib/utils';

type Tone = 'brand' | 'success' | 'accent' | 'violet' | 'slate' | 'warning';

const toneClasses: Record<Tone, string> = {
  brand: 'text-brand-600',
  success: 'text-emerald-600',
  accent: 'text-amber-500',
  violet: 'text-violet-600',
  slate: 'text-neutral-500',
  warning: 'text-amber-600',
};

interface StatCardProps {
  label: string;
  value: string | number;
  sub?: string;
  icon?: LucideIcon;
  tone?: Tone;
  to?: string;
}

export function StatCard({ label, value, sub, icon: Icon, tone = 'brand', to }: StatCardProps) {
  const body = (
    <>
      {Icon && (
        <div className={cn('mb-3 flex h-9 w-9 items-center justify-center rounded-xl bg-ink-50', toneClasses[tone])}>
          <Icon className="h-4.5 w-4.5" />
        </div>
      )}
      <p className="text-xs font-medium text-neutral-500">{label}</p>
      <p className="mt-1 text-2xl font-bold tracking-tight text-neutral-900">{value}</p>
      {sub && <p className="mt-1 text-xs text-neutral-400">{sub}</p>}
      {to && (
        <span className="absolute right-3 top-3 text-neutral-300 transition-colors group-hover:text-brand-600">
          <ArrowUpRight className="h-4 w-4" />
        </span>
      )}
    </>
  );

  const baseClass = 'relative rounded-2xl border border-ink-100 bg-white p-4 shadow-card';
  if (to) {
    return (
      <Link
        to={to}
        className={cn(
          baseClass,
          'group block transition-all hover:-translate-y-0.5 hover:border-brand-200 hover:shadow-float focus:outline-none focus:ring-2 focus:ring-brand-500 focus:ring-offset-2',
        )}
      >
        {body}
      </Link>
    );
  }
  return <div className={baseClass}>{body}</div>;
}