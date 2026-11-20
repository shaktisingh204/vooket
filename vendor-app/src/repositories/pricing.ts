import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { VendorMarkupInfo } from '@/lib/markup';

/** Platform markup applied to this vendor's prices (GET /vendor/products/pricing). */
export const pricingApi = {
  info: () => api<VendorMarkupInfo>('/vendor/products/pricing'),
};

export function useVendorMarkup() {
  return useQuery({ queryKey: ['vendor-markup'], queryFn: () => pricingApi.info(), staleTime: 5 * 60_000, retry: false });
}
