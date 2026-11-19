import { api, apiClient, apiPayload, upload } from '@/lib/api';
import type { Paginated } from '@/typings/api';
import type { AdminDeliveryPartner, AdminDriver, AdminProduct } from '@/typings/models';

type PaginationMeta = { current_page: number; last_page: number; per_page: number; total: number };

function qs(params: Record<string, string | number | boolean | null | undefined>): string {
  const query = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v === null || v === undefined || v === '' || v === false) return;
    query.set(k, v === true ? '1' : String(v));
  });
  const s = query.toString();
  return s ? `?${s}` : '';
}

async function paginated<T>(path: string): Promise<Paginated<T>> {
  const payload = await apiPayload<T[]>(path);
  const items = Array.isArray(payload.data) ? payload.data : [];
  const meta = (payload.meta?.pagination ?? {}) as Partial<PaginationMeta>;
  return {
    data: items,
    current_page: meta.current_page ?? 1,
    last_page: meta.last_page ?? 1,
    per_page: meta.per_page ?? items.length,
    total: meta.total ?? items.length,
  };
}

// ---------------------------------------------------------------- onboarding

export type KycDocumentType = 'license' | 'insurance' | 'rc' | 'profile_photo' | 'aadhar';

export interface KycUpload {
  type: KycDocumentType;
  file: File;
}

export interface OnboardCommon {
  name: string;
  email: string;
  phone: string;
  password: string;
  approve: boolean;
  vehicle_number: string;
  vehicle_model?: string;
  vehicle_color?: string;
  license_number: string;
  license_expiry: string;
  aadhar_number: string;
  bank_account_name?: string;
  bank_account_number?: string;
  bank_ifsc?: string;
  bank_name?: string;
}

export interface OnboardDeliveryPartner extends OnboardCommon {
  vehicle_type: 'bike' | 'scooter' | 'bicycle' | 'car';
  service_types: ('food' | 'grocery')[];
  zone_id: number;
}

export interface OnboardDriver extends OnboardCommon {
  vehicle_type_id: number;
  pan_number?: string;
}

function onboardingForm(body: OnboardCommon & Record<string, unknown>, documents: KycUpload[]): FormData {
  const form = new FormData();
  Object.entries(body).forEach(([key, value]) => {
    if (value === undefined || value === null || value === '') return;
    if (Array.isArray(value)) {
      value.forEach((item) => form.append(`${key}[]`, String(item)));
    } else if (typeof value === 'boolean') {
      form.append(key, value ? '1' : '0');
    } else {
      form.append(key, String(value));
    }
  });
  documents.forEach((doc, i) => {
    form.append(`documents[${i}][type]`, doc.type);
    form.append(`documents[${i}][file]`, doc.file);
  });
  return form;
}

function documentsForm(documents: KycUpload[]): FormData {
  const form = new FormData();
  documents.forEach((doc, i) => {
    form.append(`documents[${i}][type]`, doc.type);
    form.append(`documents[${i}][file]`, doc.file);
  });
  return form;
}

export const partnerOnboardingApi = {
  createDeliveryPartner: (body: OnboardDeliveryPartner, documents: KycUpload[]) =>
    upload<AdminDeliveryPartner>('/admin/delivery-partners', onboardingForm({ ...body }, documents)),
  createDriver: (body: OnboardDriver, documents: KycUpload[]) =>
    upload<AdminDriver>('/admin/drivers', onboardingForm({ ...body }, documents)),
  uploadDeliveryPartnerDocuments: (id: number, documents: KycUpload[]) =>
    upload<unknown>(`/admin/delivery-partners/${id}/documents`, documentsForm(documents)),
  uploadDriverDocuments: (id: number, documents: KycUpload[]) =>
    upload<unknown>(`/admin/drivers/${id}/documents`, documentsForm(documents)),
};

// --------------------------------------------------------------- KYC review

export type KycReviewOwner = 'driver' | 'delivery_partner' | 'vendor';
export type KycReviewStatus = 'approved' | 'rejected' | 'pending';

const reviewBase: Record<KycReviewOwner, string> = {
  driver: '/admin/drivers',
  delivery_partner: '/admin/delivery-partners',
  vendor: '/admin/vendors',
};

/**
 * Per-document KYC decision. `documentKey` is the document id for drivers and
 * vendors and the list position for delivery partners (same as downloads).
 */
export const kycReviewApi = {
  review: (owner: KycReviewOwner, ownerId: number, documentKey: number, status: KycReviewStatus, rejectionReason?: string) =>
    // A vendor document decision needs vendors.approve, hence the `/review` suffix.
    apiClient.put<unknown>(`${reviewBase[owner]}/${ownerId}/documents/${documentKey}${owner === 'vendor' ? '/review' : ''}`, {
      status,
      rejection_reason: status === 'rejected' ? rejectionReason ?? '' : null,
    }),
};

// ------------------------------------------------------ dark store catalogue

export interface DarkStoreProductPayload {
  name?: string;
  category_id?: number;
  price?: number;
  compare_at_price?: number | null;
  cost_price?: number | null;
  description?: string | null;
  image?: string | null;
  sku?: string | null;
  barcode?: string | null;
  unit_type?: string | null;
  unit_value?: number | null;
  unit_label?: string | null;
  min_order_qty?: number;
  max_order_qty?: number | null;
  is_active?: boolean;
  is_available?: boolean;
  is_featured?: boolean;
  track_inventory?: boolean;
  quantity?: number;
  expected_quantity?: number | null;
  low_stock_threshold?: number;
}

export interface GroceryCategoryOption {
  id: number;
  name: string;
  slug: string;
  parent_id: number | null;
}

export const darkStoreProductsApi = {
  list: (storeId: number, params: { page?: number; search?: string | null; category_id?: number | null; low_stock?: boolean } = {}) =>
    paginated<AdminProduct>(`/admin/dark-stores/${storeId}/products${qs({ per_page: 20, ...params })}`),
  categories: (storeId: number) => api<GroceryCategoryOption[]>(`/admin/dark-stores/${storeId}/products/categories`),
  create: (storeId: number, body: DarkStoreProductPayload) =>
    apiClient.post<AdminProduct>(`/admin/dark-stores/${storeId}/products`, body),
  update: (storeId: number, productId: number, body: DarkStoreProductPayload) =>
    apiClient.put<AdminProduct>(`/admin/dark-stores/${storeId}/products/${productId}`, body),
  remove: (storeId: number, productId: number) => apiClient.delete(`/admin/dark-stores/${storeId}/products/${productId}`),
  setStock: (storeId: number, productId: number, body: { quantity: number; expected_quantity?: number | null; low_stock_threshold?: number }) =>
    apiClient.put<{ product: AdminProduct }>(`/admin/dark-stores/${storeId}/products/${productId}/stock`, body),
  uploadImage: (storeId: number, file: File) => {
    const form = new FormData();
    form.append('image', file);
    return upload<{ image: string }>(`/admin/dark-stores/${storeId}/products/upload-image`, form);
  },
};

/** Stock correction for any grocery product (vendor stores and dark stores). */
export const productStockApi = {
  set: (productId: number, body: { quantity: number; expected_quantity?: number | null; low_stock_threshold?: number }) =>
    apiClient.put<{ product: AdminProduct }>(`/admin/products/${productId}/stock`, body),
};

// --------------------------------------------------------- commission rules

export interface CommissionRule {
  id: number;
  name: string;
  service: 'food' | 'grocery';
  type: 'percentage' | 'fixed';
  percentage_rate: string | null;
  fixed_amount: string | null;
  min_amount: string | null;
  max_amount: string | null;
  vendor_id: number | null;
  vendor: { id: number; business_name: string; vendor_type: string } | null;
  effective_from: string | null;
  effective_to: string | null;
  priority: number;
  is_active: boolean;
  is_live: boolean;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface CommissionRulePayload {
  name: string;
  service: 'food' | 'grocery';
  type: 'percentage' | 'fixed';
  percentage_rate?: number | null;
  fixed_amount?: number | null;
  min_amount?: number | null;
  max_amount?: number | null;
  vendor_id?: number | null;
  effective_from?: string | null;
  effective_to?: string | null;
  priority?: number;
  is_active?: boolean;
}

export const commissionRulesApi = {
  list: (params: { service?: string | null } = {}) => api<CommissionRule[]>(`/admin/commission-rules${qs(params)}`),
  create: (body: CommissionRulePayload) => apiClient.post<CommissionRule>('/admin/commission-rules', body),
  update: (id: number, body: Partial<CommissionRulePayload>) => apiClient.put<CommissionRule>(`/admin/commission-rules/${id}`, body),
  remove: (id: number) => apiClient.delete(`/admin/commission-rules/${id}`),
};

// ------------------------------------------------------------------ geocode

export interface GeocodePlace {
  place_id: string | null;
  main?: string | null;
  secondary?: string | null;
  formatted_address?: string | null;
  address?: string | null;
  latitude: number | null;
  longitude: number | null;
}

/** Server-side geocoding (uses the server Maps key, so no browser Places API is needed). */
export const geocodeApi = {
  search: (q: string) => api<{ results: GeocodePlace[] }>(`/geocode/search${qs({ q, country: 'in' })}`),
  details: (placeId: string) => api<GeocodePlace>(`/geocode/details${qs({ place_id: placeId })}`),
  reverse: (lat: number, lng: number) => api<GeocodePlace>(`/geocode/reverse${qs({ lat, lng })}`),
};
