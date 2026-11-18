/**
 * Drivers and delivery partners keep approval in `status` and availability in
 * `is_online`. Older rows may still carry an availability value in `status`
 * (online/offline/on_trip/on_delivery); those accounts are approved.
 */
export function approvalStatus(status: string | null | undefined): string {
  const key = (status ?? 'pending').toLowerCase().replace(/\s+/g, '_');
  return ['online', 'offline', 'on_trip', 'on_delivery'].includes(key) ? 'approved' : key;
}

export function availabilityLabel(isOnline: boolean | null | undefined, isBusy?: boolean | null): string {
  if (!isOnline) return 'offline';
  return isBusy ? 'busy' : 'online';
}
