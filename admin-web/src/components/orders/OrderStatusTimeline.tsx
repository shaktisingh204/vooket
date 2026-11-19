import { formatDateTime } from '@/lib/utils';
import type { AdminOrderStatusEntry } from '@/typings/models';

const actorLabel: Record<string, string> = {
  customer: 'Customer',
  user: 'Customer',
  vendor: 'Store',
  dark_store_staff: 'Store staff',
  delivery_partner: 'Delivery partner',
  partner: 'Delivery partner',
  admin: 'Admin',
  system: 'System',
};

const humanise = (status: string) => status.toLowerCase().replace(/_/g, ' ');

function elapsed(from: string | null, to: string | null): string | null {
  if (!from || !to) return null;
  const ms = new Date(to).getTime() - new Date(from).getTime();
  if (!Number.isFinite(ms) || ms < 0) return null;
  const minutes = Math.round(ms / 60000);
  if (minutes < 1) return '<1 min';
  if (minutes < 60) return `${minutes} min`;
  const hours = Math.floor(minutes / 60);
  return `${hours} h ${minutes % 60} min`;
}

/** Vertical timeline of every recorded status change of an order. */
export function OrderStatusTimeline({ entries }: { entries: AdminOrderStatusEntry[] }) {
  return (
    <div className="mt-4 rounded-lg border border-neutral-200 bg-white p-3">
      <p className="mb-3 text-xs font-semibold uppercase tracking-wide text-neutral-500">Status timeline</p>
      <ol className="relative ml-2 border-l border-neutral-200">
        {entries.map((entry, i) => {
          const actor = entry.changed_by_type ? (actorLabel[entry.changed_by_type] ?? humanise(entry.changed_by_type)) : null;
          const gap = i > 0 ? elapsed(entries[i - 1].changed_at, entry.changed_at) : null;
          const last = i === entries.length - 1;
          const cancelled = entry.status === 'CANCELLED';
          return (
            <li key={entry.id} className="mb-3 ml-4 last:mb-0">
              <span
                className={`absolute -left-[5px] mt-1.5 h-2.5 w-2.5 rounded-full ring-2 ring-white ${
                  cancelled ? 'bg-red-500' : last ? 'bg-brand-600' : 'bg-neutral-300'
                }`}
              />
              <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                <p className={`text-sm font-semibold capitalize ${cancelled ? 'text-red-700' : 'text-neutral-900'}`}>{humanise(entry.status)}</p>
                <p className="text-xs text-neutral-400">
                  {formatDateTime(entry.changed_at)}
                  {gap && <span className="ml-1 text-neutral-300">(+{gap})</span>}
                </p>
              </div>
              {(actor || entry.changed_by_name) && (
                <p className="text-xs text-neutral-500">
                  by {[actor, entry.changed_by_name].filter(Boolean).join(' · ')}
                </p>
              )}
              {entry.notes && <p className="mt-0.5 text-xs italic text-neutral-500">“{entry.notes}”</p>}
            </li>
          );
        })}
      </ol>
    </div>
  );
}
