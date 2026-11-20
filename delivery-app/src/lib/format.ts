import type { Address } from '@/api/types';

export function toNum(v: string | number | null | undefined): number {
  if (v === null || v === undefined || v === '') return 0;
  const n = typeof v === 'number' ? v : Number(v);
  return Number.isFinite(n) ? n : 0;
}

export function money(v: string | number | null | undefined): string {
  return `₹${toNum(v).toLocaleString('en-IN', { minimumFractionDigits: 0, maximumFractionDigits: 2 })}`;
}

export function formatAddress(address?: Address | null): string {
  if (!address) return '—';
  const parts = [address.address_line_1, address.address_line_2, address.landmark, address.city, address.postal_code].filter(
    Boolean,
  );
  return parts.length ? parts.join(', ') : `#${address.id}`;
}

export function formatDate(iso?: string | null): string {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return d.toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

export function titleCase(s?: string | null): string {
  if (!s) return '';
  return s
    .toLowerCase()
    .replace(/_/g, ' ')
    .replace(/\b\w/g, (c) => c.toUpperCase());
}

export function secondsLeft(expiresAt?: string | null, fallbackSeconds = 30, receivedAt = Date.now()): number {
  if (expiresAt) {
    const t = new Date(expiresAt).getTime();
    if (!Number.isNaN(t)) return Math.max(0, Math.round((t - Date.now()) / 1000));
  }
  return Math.max(0, fallbackSeconds - Math.round((Date.now() - receivedAt) / 1000));
}

const ETA_STAGE: Record<string, string> = {
  to_pickup: 'to pickup',
  to_customer: 'to customer',
  to_destination: 'to drop',
};

/**
 * Server ETA as shown to the customer: "6 min to customer", "Arrived", or
 * null when the server has no ETA (job not moving yet).
 */
export function formatEta(eta?: { minutes: number | null; stage: string | null; distance_km?: number | null } | null): string | null {
  if (!eta || eta.minutes === null || eta.minutes === undefined) return null;
  if (eta.minutes === 0) return 'Arrived';
  const stage = eta.stage ? (ETA_STAGE[eta.stage] ?? '') : '';
  const distance = eta.distance_km !== null && eta.distance_km !== undefined ? ` · ${eta.distance_km} km` : '';
  return `${eta.minutes} min${stage ? ` ${stage}` : ''}${distance}`;
}

/** Indian PIN code: six digits, not starting with 0 (same rule as the API). */
export function isValidPincode(value: string): boolean {
  return /^[1-9][0-9]{5}$/.test(value.trim());
}
