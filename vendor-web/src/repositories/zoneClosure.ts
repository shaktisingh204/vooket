import { api } from '@/lib/api';

/**
 * A temporary pause of the vendor's service in its zone, set by Vooket
 * (riot, festival, bad weather...). While it is active customers in the zone
 * cannot order from the store.
 */
export interface VendorZoneClosure {
  id: number;
  zone_id: number;
  zone_name: string | null;
  service: 'food' | 'grocery' | 'ride' | 'all';
  reason_code: string;
  reason_label: string;
  /** Reason text to show (preset label, or Vooket's own text for "Other"). */
  reason: string;
  message: string | null;
  closed_at: string | null;
  reopens_at: string | null;
  reopens_at_label: string | null;
  until_further_notice: boolean;
  /** "Temporarily closed by Vooket: <reason>. Reopens <time>." */
  vendor_message: string;
}

export const zoneClosureApi = {
  /** `closure` is null while the vendor's service is open. */
  get: () => api<{ closure: VendorZoneClosure | null }>('/vendor/zone-closure'),
};
