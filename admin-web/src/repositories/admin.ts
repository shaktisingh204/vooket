import { api, apiBlob, apiClient, apiPayload, upload } from '@/lib/api';
import type {
  AdminBanner,
  AdminCategory,
  AdminCategoryDetail,
  AdminCoupon,
  AdminDashboard,
  AdminDeliveryPartner,
  AdminDeliveryPartnerCandidate,
  AdminDeliveryPartnerDetail,
  AdminDispatchLog,
  AdminDriver,
  AdminDriverDetail,
  AdminFareRule,
  AdminFareRuleCopyResult,
  AdminFareRuleList,
  AdminFareRulePreview,
  AdminFeatureFlag,
  AdminGeoDistrict,
  AdminGeoState,
  AdminGeoZone,
  AdminIntegration,
  AdminIntegrationDetail,
  GoLiveReport,
  AdminOrder,
  AdminOrderAssignResult,
  AdminOrderRefund,
  AdminPayout,
  AdminPayoutDetail,
  AdminProduct,
  AdminRestaurant,
  AdminRole,
  AdminRoleDetail,
  AdminSetting,
  AdminStore,
  AdminUser,
  AdminVendor,
  AdminVendorDetail,
  AdminVehicleType,
  AdminWebhookSubscription,
  AdminZone,
  AdminZoneClosure,
  AdminZonePolygonPoint,
  ZoneClosureReason,
  ZoneClosureService,
  AdminZoneWeather,
  CategoryServiceType,
  MapsClientConfig,
  PartnerReviewStatus,
  WebhookDelivery,
  WebhookEventDefinition,
} from '@/typings/models';
import type { Paginated } from '@/typings/api';

type FilterParams = {
  page?: number;
  per_page?: number;
  search?: string | null;
  status?: string | null;
  service?: 'food' | 'grocery' | 'ride' | null;
  service_type?: 'food' | 'grocery' | null;
  group?: string | null;
  placement?: string | null;
  user_type?: string | null;
  /** Customers list: COD permission filter. */
  cod?: 'enabled' | 'disabled' | '' | null;
  vendor_id?: number | null;
  delivery_partner_id?: number | null;
  /** Orders list: one customer's full history. */
  user_id?: number | null;
  low_stock?: boolean;
  vendor_type?: 'restaurant' | 'grocery' | null;
  /** Payouts page category (vendor / partner / rider / grocery_schedule_partner). */
  category?: string | null;
  zone_id?: number | null;
  /** Inclusive created-at date range (YYYY-MM-DD). */
  from?: string | null;
  to?: string | null;
  /** State -> District -> Zone filters (Stores section lists). */
  state_id?: number | null;
  district_id?: number | null;
  /** Stores only: true = dark stores, false = everything except dark stores. */
  dark?: boolean | null;
};

type PaginationMeta = { current_page: number; last_page: number; per_page: number; total: number };

type LaravelPaginator<T> = PaginationMeta & { data: T[] };

function isPaginator<T>(value: unknown): value is LaravelPaginator<T> {
  return (
    typeof value === 'object' &&
    value !== null &&
    Array.isArray((value as { data?: unknown }).data) &&
    typeof (value as { total?: unknown }).total === 'number'
  );
}

async function listEndpoint<T>(path: string, params: FilterParams): Promise<Paginated<T>> {
  const query = new URLSearchParams();
  if (params.page) query.set('page', String(params.page));
  if (params.per_page) query.set('per_page', String(params.per_page));
  if (params.search) query.set('search', params.search);
  if (params.status) query.set('status', params.status);
  if (params.service) query.set('service', params.service);
  if (params.service_type) query.set('service_type', params.service_type);
  if (params.group) query.set('group', params.group);
  if (params.placement) query.set('placement', params.placement);
  if (params.user_type) query.set('user_type', params.user_type);
  if (params.cod) query.set('cod', params.cod);
  if (params.vendor_id) query.set('vendor_id', String(params.vendor_id));
  if (params.delivery_partner_id) query.set('delivery_partner_id', String(params.delivery_partner_id));
  if (params.user_id) query.set('user_id', String(params.user_id));
  if (params.low_stock) query.set('low_stock', '1');
  if (params.vendor_type) query.set('vendor_type', params.vendor_type);
  if (params.category) query.set('category', params.category);
  if (params.zone_id) query.set('zone_id', String(params.zone_id));
  if (params.from) query.set('from', params.from);
  if (params.to) query.set('to', params.to);
  if (params.state_id) query.set('state_id', String(params.state_id));
  if (params.district_id) query.set('district_id', String(params.district_id));
  if (params.dark !== null && params.dark !== undefined) query.set('dark', params.dark ? '1' : '0');
  const qs = query.toString();
  const payload = await apiPayload<T[]>(`${path}${qs ? `?${qs}` : ''}`);
  const raw = payload.data;
  const paginator = isPaginator<T>(raw) ? raw : null;
  const items: T[] = paginator ? paginator.data : (raw as T[]);
  const meta = (payload.meta?.pagination ?? {}) as Partial<PaginationMeta>;
  return {
    data: items,
    current_page: meta.current_page ?? paginator?.current_page ?? 1,
    last_page: meta.last_page ?? paginator?.last_page ?? 1,
    per_page: meta.per_page ?? paginator?.per_page ?? items.length,
    total: meta.total ?? paginator?.total ?? items.length,
    meta: payload.meta && typeof payload.meta === 'object' && !Array.isArray(payload.meta) ? payload.meta : undefined,
  };
}

export const dashboardApi = {
  get: (days = 7): Promise<AdminDashboard> => api<AdminDashboard>(`/admin/dashboard?days=${days}`),
};

export const mapsApi = {
  config: () => api<MapsClientConfig>('/config/maps'),
};

export const adminAuthApi = {
  login: (email: string, password: string) =>
    apiClient.post<{ token: string; user: { id: number; name: string; email: string; roles?: { id: number; name: string; slug: string }[] } }>(
      '/auth/login/email',
      { email, password }
    ),
  me: () => api<AdminUser>('/admin/me'),
  logout: () => apiClient.post('/auth/logout'),
};

export const usersApi = {
  list: (params: FilterParams = {}) => listEndpoint<AdminUser>('/admin/users', params),
  get: (id: number) => api<AdminUser>(`/admin/users/${id}`),
  setStatus: (id: number, action: 'activate' | 'ban', ban_reason?: string) =>
    apiClient.put<AdminUser>(`/admin/users/${id}/status`, { action, ban_reason }),
};

export const vendorsApi = {
  list: (params: FilterParams = {}) => listEndpoint<AdminVendor>('/admin/vendors', params),
  get: (id: number) => api<AdminVendorDetail>(`/admin/vendors/${id}`),
  review: (id: number, body: { action: 'approve' | 'reject' | 'suspend' | 'reactivate'; rejection_reason?: string; suspension_reason?: string; commission_rate?: number }) =>
    apiClient.post<AdminVendor>(`/admin/vendors/${id}/review`, body),
  updateCommission: (id: number, commission_rate: number) =>
    apiClient.put<AdminVendor>(`/admin/vendors/${id}/commission`, { commission_rate }),

  /**
   * Ask the backend to start a vendor impersonation session.
   *
   * Returns a server-built handoff URL containing a short-lived, single-use
   * exchange code. No vendor credential is involved at any point: the admin
   * never supplies or receives a vendor password.
   */
  impersonate: (id: number, reason?: string) =>
    apiClient.post<{
      handoff_url: string;
      expires_at: string;
      reason: string | null;
      vendor: { id: number; business_name: string; vendor_type: string; status: string };
    }>(`/admin/vendors/${id}/impersonate`, reason ? { reason } : {}),
};

export const payoutsApi = {
  list: (params: FilterParams = {}) => listEndpoint<AdminPayout>('/admin/payouts', params),
  get: (id: number) => api<AdminPayoutDetail>(`/admin/payouts/${id}`),
  processing: (id: number) => apiClient.post<AdminPayout>(`/admin/payouts/${id}/processing`),
  paid: (id: number, utr: string, adminRemark?: string) =>
    apiClient.post<AdminPayout>(`/admin/payouts/${id}/paid`, { utr, admin_remark: adminRemark ?? null }),
  failed: (id: number, reason?: string) => apiClient.post<AdminPayout>(`/admin/payouts/${id}/failed`, { reason }),
};

export const restaurantsApi = {
  list: (params: FilterParams = {}) => listEndpoint<AdminRestaurant>('/admin/restaurants', params),
  get: (id: number) => api<AdminRestaurant>(`/admin/restaurants/${id}`),
  toggle: (id: number, field: 'is_open' | 'is_featured' | 'dine_in' | 'is_veg' | 'is_halal') =>
    apiClient.post<AdminRestaurant>(`/admin/restaurants/${id}/toggle`, { field }),
  create: (body: Record<string, unknown>) => apiClient.post<AdminRestaurant>('/admin/restaurants', body),
  update: (id: number, body: Record<string, unknown>) => apiClient.put<AdminRestaurant>(`/admin/restaurants/${id}`, body),
};

export const storesApi = {
  list: (params: FilterParams = {}) => listEndpoint<AdminStore>('/admin/stores', params),
  get: (id: number) => api<AdminStore>(`/admin/stores/${id}`),
  toggle: (id: number, field: 'is_open' | 'is_featured') =>
    apiClient.post<AdminStore>(`/admin/stores/${id}/toggle`, { field }),
  /** Admin-only: also used to create dark stores (store_type "dark_store"). */
  create: (body: Record<string, unknown>) => apiClient.post<AdminStore>('/admin/stores', body),
  update: (id: number, body: Record<string, unknown>) => apiClient.put<AdminStore>(`/admin/stores/${id}`, body),
};

/** State -> District -> Zone lists for the Stores section filters and forms. */
export const geoApi = {
  states: () => api<AdminGeoState[]>('/admin/geo/states'),
  districts: (stateId?: number | null) =>
    api<AdminGeoDistrict[]>(`/admin/geo/districts${stateId ? `?state_id=${stateId}` : ''}`),
  zones: (params: { state_id?: number | null; district_id?: number | null } = {}) => {
    const query = new URLSearchParams();
    if (params.state_id) query.set('state_id', String(params.state_id));
    if (params.district_id) query.set('district_id', String(params.district_id));
    const qs = query.toString();
    return api<AdminGeoZone[]>(`/admin/geo/zones${qs ? `?${qs}` : ''}`);
  },
  createDistrict: (body: { state_id: number; name: string }) => apiClient.post<AdminGeoDistrict>('/admin/geo/districts', body),
};

export const productsApi = {
  list: (params: FilterParams = {}) => listEndpoint<AdminProduct>('/admin/products', params),
  toggle: (id: number, field: 'is_active' | 'is_available' | 'is_featured') =>
    apiClient.post<AdminProduct>(`/admin/products/${id}/toggle`, { field }),
  /** Meals a food dish fits on the customer time-of-day rail; [] = infer from the name. */
  setMealTimes: (id: number, mealTimes: string[]) =>
    apiClient.put<AdminProduct>(`/admin/products/${id}/meal-times`, { meal_times: mealTimes }),
};

type CategoryListParams = {
  page?: number;
  per_page?: number;
  search?: string | null;
  service_type?: CategoryServiceType | null;
  status?: 'active' | 'inactive' | null;
  featured?: boolean | null;
  trashed?: boolean | null;
  parent_id?: number | string | null;
  state_id?: number | null;
  district_id?: number | null;
  zone_id?: number | null;
  /** One store's categories (linked to its outlet or holding its products). */
  vendor_id?: number | null;
};

export const categoriesApi = {
  list: async (params: CategoryListParams = {}): Promise<Paginated<AdminCategory>> => {
    const query = new URLSearchParams();
    if (params.page) query.set('page', String(params.page));
    if (params.per_page) query.set('per_page', String(params.per_page));
    if (params.search) query.set('search', params.search);
    if (params.service_type) query.set('service_type', params.service_type);
    if (params.status) query.set('status', params.status);
    if (params.featured !== null && params.featured !== undefined) query.set('featured', params.featured ? '1' : '0');
    if (params.trashed) query.set('trashed', '1');
    if (params.parent_id !== null && params.parent_id !== undefined) query.set('parent_id', String(params.parent_id));
    if (params.state_id) query.set('state_id', String(params.state_id));
    if (params.district_id) query.set('district_id', String(params.district_id));
    if (params.zone_id) query.set('zone_id', String(params.zone_id));
    if (params.vendor_id) query.set('vendor_id', String(params.vendor_id));
    const qs = query.toString();
    const payload = await apiPayload<AdminCategory[]>(`/admin/categories${qs ? `?${qs}` : ''}`);
    const meta = (payload.meta?.pagination ?? {}) as Partial<PaginationMeta>;
    const items = payload.data ?? [];
    return {
      data: items,
      current_page: meta.current_page ?? 1,
      last_page: meta.last_page ?? 1,
      per_page: meta.per_page ?? items.length,
      total: meta.total ?? items.length,
    };
  },
  tree: (service_type?: CategoryServiceType) =>
    api<AdminCategory[]>(`/admin/categories/tree${service_type ? `?service_type=${service_type}` : ''}`),
  get: (id: number) => api<AdminCategoryDetail>(`/admin/categories/${id}`),
  create: (body: Record<string, unknown>) => apiClient.post<AdminCategory>('/admin/categories', body),
  update: (id: number, body: Record<string, unknown>) => apiClient.put<AdminCategory>(`/admin/categories/${id}`, body),
  remove: (id: number, force = false) => apiClient.delete<{ id: number; deleted_at: string }>(`/admin/categories/${id}${force ? '?force=1' : ''}`),
  restore: (id: number) => apiClient.post<AdminCategory>(`/admin/categories/${id}/restore`),
  reorder: (items: { id: number; sort_order: number }[]) => apiClient.post<number[]>('/admin/categories/reorder', { items }),
  toggle: (id: number, cascade = false) => apiClient.post<{ id: number; is_active: boolean; affected_ids: number[] }>(`/admin/categories/${id}/toggle`, { cascade }),
  toggleFeatured: (id: number) => apiClient.post<{ id: number; is_featured: boolean }>(`/admin/categories/${id}/toggle-featured`),
  uploadImage: (file: File) => {
    const formData = new FormData();
    formData.append('image', file);
    return upload<{ image: string }>('/admin/categories/upload-image', formData);
  },
  removeImage: (id: number) => apiClient.delete<{ id: number; image: null }>(`/admin/categories/${id}/image`),
  uploadNavigationIcon: (file: File) => {
    const formData = new FormData();
    formData.append('image', file);
    return upload<{ navigation_icon: string }>('/admin/categories/upload-navigation-icon', formData);
  },
  removeNavigationIcon: (id: number) =>
    apiClient.delete<{ id: number; navigation_icon: null }>(`/admin/categories/${id}/navigation-icon`),
  bulk: (action: 'activate' | 'deactivate' | 'delete' | 'restore', ids: number[], cascade = false) =>
    apiClient.post<{ action: string; ids: number[] }>('/admin/categories/bulk', { action, ids, cascade }),
};

export const ordersApi = {
  list: (params: FilterParams = {}) => listEndpoint<AdminOrder>('/admin/orders', params),
  get: (id: number) => api<AdminOrder>(`/admin/orders/${id}`),
  setStatus: (id: number, status: string, note?: string) =>
    apiClient.put<AdminOrder>(`/admin/orders/${id}/status`, { status, note }),
  eligibleDeliveryPartners: (id: number) =>
    api<AdminDeliveryPartnerCandidate[]>(`/admin/orders/${id}/eligible-delivery-partners`),
  assignDeliveryPartner: (id: number, deliveryPartnerId: number, note?: string) =>
    apiClient.post<AdminOrderAssignResult>(`/admin/orders/${id}/assign-delivery-partner`, {
      delivery_partner_id: deliveryPartnerId,
      note,
    }),
};

export const dispatchApi = {
  logs: (params: FilterParams = {}) => listEndpoint<AdminDispatchLog>('/admin/dispatch-logs', params),
};

export const couponsApi = {
  list: (params: FilterParams = {}) => listEndpoint<AdminCoupon>('/admin/coupons', params),
  get: (id: number) => api<AdminCoupon>(`/admin/coupons/${id}`),
  create: (body: Record<string, unknown>) => apiClient.post<AdminCoupon>('/admin/coupons', body),
  update: (id: number, body: Record<string, unknown>) => apiClient.put<AdminCoupon>(`/admin/coupons/${id}`, body),
  setActive: (id: number, is_active: boolean) => apiClient.put<AdminCoupon>(`/admin/coupons/${id}`, { is_active }),
  remove: (id: number) => apiClient.delete(`/admin/coupons/${id}`),
};

export const bannersApi = {
  list: (params: FilterParams = {}) => listEndpoint<AdminBanner>('/admin/banners', params),
  get: (id: number) => api<AdminBanner>(`/admin/banners/${id}`),
  create: (body: Record<string, unknown>) => apiClient.post<AdminBanner>('/admin/banners', body),
  update: (id: number, body: Record<string, unknown>) => apiClient.put<AdminBanner>(`/admin/banners/${id}`, body),
  toggle: (id: number) => apiClient.post<AdminBanner>(`/admin/banners/${id}/toggle`),
  remove: (id: number) => apiClient.delete(`/admin/banners/${id}`),
  uploadImage: (file: File) => {
    const formData = new FormData();
    formData.append('image', file);
    return upload<{ image: string }>('/admin/banners/upload', formData);
  },
  uploadVideo: (file: File) => {
    const formData = new FormData();
    formData.append('video', file);
    return upload<{ video: string }>('/admin/banners/upload-video', formData);
  },
};

export const featureFlagsApi = {
  list: () => api<AdminFeatureFlag[]>('/admin/feature-flags'),
  toggle: (id: number) => apiClient.post<AdminFeatureFlag>(`/admin/feature-flags/${id}/toggle`),
};

export const rolesApi = {
  list: () => api<AdminRole[]>('/admin/roles'),
  get: (id: number) => api<AdminRoleDetail>(`/admin/roles/${id}`),
  create: (name: string, description?: string | null) =>
    apiClient.post<AdminRole>('/admin/roles', description ? { name, description } : { name }),
  /** Rename a role (display name / designation) and edit its description; the slug never changes. */
  update: (id: number, body: { name: string; description?: string | null }) => apiClient.put<AdminRole>(`/admin/roles/${id}`, body),
  updatePermissions: (id: number, permissions: number[]) =>
    apiClient.put<AdminRole>(`/admin/roles/${id}/permissions`, { permissions }),
  modules: () => api<string[]>('/admin/roles/modules'),
};

export const fareRulesApi = {
  /** Every fare rule with its zone and effective commission, plus the global ride commission. */
  list: async (): Promise<AdminFareRuleList> => {
    const payload = await apiPayload<AdminFareRule[]>('/admin/fare-rules');
    const rules = Array.isArray(payload.data) ? payload.data : [];
    const fromMeta = payload.meta?.global_commission_percent;
    const fromRule = rules.find((r) => r.global_commission_percent != null)?.global_commission_percent;
    const global = fromMeta != null ? Number(fromMeta) : fromRule != null ? Number(fromRule) : null;
    return { rules, global_commission_percent: global };
  },
  get: (id: number) => api<AdminFareRule>(`/admin/fare-rules/${id}`),
  create: (body: Record<string, unknown>) => apiClient.post<AdminFareRule>('/admin/fare-rules', body),
  update: (id: number, body: Record<string, unknown>) => apiClient.put<AdminFareRule>(`/admin/fare-rules/${id}`, body),
  toggle: (id: number) => apiClient.post<AdminFareRule>(`/admin/fare-rules/${id}/toggle`),
  remove: (id: number) => apiClient.delete(`/admin/fare-rules/${id}`),
  preview: (body: Record<string, unknown>) => apiClient.post<AdminFareRulePreview>('/admin/fare-rules/preview', body),
  /** Clone the global (or another zone's) rules into a zone in one go. */
  copyToZone: (body: {
    zone_id: number;
    source_zone_id?: number | null;
    vehicle_type_ids?: number[];
    overwrite?: boolean;
    commission_percent?: number | null;
  }) => apiPayload<AdminFareRuleCopyResult>('/admin/fare-rules/copy-to-zone', { method: 'POST', body }),
};

export const settingsApi = {
  list: (group?: string) => listEndpoint<AdminSetting>('/admin/app-settings', { group: group ?? null }),
  groups: () => api<string[]>('/admin/app-setting-groups'),
  update: (id: number, value: unknown) => apiClient.put<AdminSetting>(`/admin/app-settings/${id}`, { value }),
  /** Upload a platform logo (multipart `logo` file). Persists to the setting immediately. */
  uploadLogo: (file: File) => {
    const form = new FormData();
    form.append('logo', file);
    return upload<AdminSetting>('/admin/settings/logo', form);
  },
  /** Remove the configured platform logo (deletes the stored file). */
  removeLogo: () => apiClient.delete<AdminSetting>('/admin/settings/logo'),

  // Operational config
  zones: () => apiPayload('/admin/zones'),
  vehicleTypes: () => api<AdminVehicleType[]>('/admin/vehicle-types'),
  deliveryFeeRules: () => api<Record<string, unknown>[]>('/admin/delivery-fee-rules'),
  toggleDeliveryFeeRule: (id: number) => apiClient.post(`/admin/delivery-fee-rules/${id}/toggle`),
  drivers: (params: FilterParams = {}) => listEndpoint<AdminDriver>('/admin/drivers', params),
  driver: (id: number) => apiClient.get<AdminDriverDetail>(`/admin/drivers/${id}`),
  updateDriver: (
    id: number,
    body: { status?: PartnerReviewStatus; is_verified?: boolean; is_online?: boolean; rejection_reason?: string | null }
  ) => apiClient.put<AdminDriver>(`/admin/drivers/${id}`, body),
  updateDriverVehicle: (
    id: number,
    body: { vehicle_type_id?: number; vehicle_number?: string; vehicle_model?: string | null; vehicle_color?: string | null }
  ) => apiClient.put<AdminDriver>(`/admin/drivers/${id}/vehicle`, body),
  deliveryPartners: (params: FilterParams = {}) => listEndpoint<AdminDeliveryPartner>('/admin/delivery-partners', params),
  deliveryPartner: (id: number) => apiClient.get<AdminDeliveryPartnerDetail>(`/admin/delivery-partners/${id}`),
  updateDeliveryPartner: (id: number, body: { status?: PartnerReviewStatus; is_online?: boolean; rejection_reason?: string | null }) =>
    apiClient.put<AdminDeliveryPartner>(`/admin/delivery-partners/${id}`, body),
  /** Email the account Laravel's password reset link (audited). The password itself is never readable. */
  sendPartnerPasswordReset: (kind: PartnerAccountKind, id: number) =>
    apiClient.post<{ email: string }>(`/admin/${partnerAccountPath(kind)}/${id}/password-reset`),
  /** Replace the password with a random temporary one, returned once (audited; signs out every device). */
  setPartnerTemporaryPassword: (kind: PartnerAccountKind, id: number) =>
    apiClient.post<{ temporary_password: string }>(`/admin/${partnerAccountPath(kind)}/${id}/temporary-password`),
};

export type KycDocumentOwner = 'driver' | 'delivery_partner' | 'vendor';

/** Rider (ride driver) or delivery partner account, for the password actions. */
export type PartnerAccountKind = 'driver' | 'delivery_partner';

function partnerAccountPath(kind: PartnerAccountKind): string {
  return kind === 'driver' ? 'drivers' : 'delivery-partners';
}

/**
 * Private KYC documents. Files are served only to an authenticated admin (or the
 * owner), so they are fetched with the bearer token and opened as a blob URL.
 * `documentKey` is the document id for drivers/vendors and the list position
 * for delivery partners.
 */
export const kycDocumentsApi = {
  download: (owner: KycDocumentOwner, ownerId: number, documentKey: number) =>
    apiBlob(`/kyc-documents/${owner}/${ownerId}/${documentKey}`),
  open: async (owner: KycDocumentOwner, ownerId: number, documentKey: number) => {
    // Open the tab synchronously so popup blockers allow it, then point it at the file.
    const tab = window.open('', '_blank');
    try {
      const blob = await kycDocumentsApi.download(owner, ownerId, documentKey);
      const url = URL.createObjectURL(blob);
      if (tab) tab.location.href = url;
      else window.open(url, '_blank', 'noopener');
      window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
    } catch (err) {
      tab?.close();
      throw err;
    }
  },
};

export const zonesApi = {
  list: (params: FilterParams = {}) => listEndpoint<AdminZone>('/admin/zones', params),
  get: (id: number) => api<AdminZone>(`/admin/zones/${id}`),
  create: (body: Record<string, unknown>) => apiClient.post<AdminZone>('/admin/zones', body),
  update: (id: number, body: Record<string, unknown>) => apiClient.put<AdminZone>(`/admin/zones/${id}`, body),
  toggleStatus: (id: number) => apiClient.post<AdminZone>(`/admin/zones/${id}/toggle`),
  remove: (id: number) => apiClient.delete(`/admin/zones/${id}`),
  validate: (polygon: AdminZonePolygonPoint[]) =>
    apiClient.post<{ valid: boolean }>('/admin/zones/validate', { polygon }),
  closures: {
    list: (zoneId: number, params: FilterParams = {}) =>
      listEndpoint<AdminZoneClosure>(`/admin/zones/${zoneId}/closures`, params),
    pause: (
      zoneId: number,
      body: {
        service: ZoneClosureService;
        reason_code: string;
        message?: string | null;
        reopens_at?: string | null;
        until_further_notice?: boolean;
      }
    ) => apiClient.post<AdminZoneClosure>(`/admin/zones/${zoneId}/closures`, body),
    reopen: (zoneId: number, closureId: number) =>
      apiClient.post<AdminZoneClosure>(`/admin/zones/${zoneId}/closures/${closureId}/reopen`),
    reasons: () => api<{ reasons: ZoneClosureReason[] }>('/admin/zones/closure-reasons'),
    updateReasons: (reasons: Array<{ code?: string; label: string }>) =>
      apiClient.put<{ reasons: ZoneClosureReason[] }>('/admin/zones/closure-reasons', { reasons }),
  },
  weather: {
    get: (id: number) => api<AdminZoneWeather>(`/admin/zones/${id}/weather`),
    update: (id: number, body: Record<string, unknown>) =>
      apiClient.put<AdminZoneWeather>(`/admin/zones/${id}/weather`, body),
  },
  deliveryConfigs: {
    global: () => api<Record<string, any>>('/admin/zones/delivery-config-global'),
    status: () =>
      api<{
        zones: Array<{
          id: number;
          name: string;
          code?: string | null;
          city?: string | null;
          is_active: boolean;
          food_enabled: boolean;
          grocery_enabled: boolean;
          configured: { food: boolean; grocery_instant: boolean; grocery_scheduled: boolean };
          missing: string[];
        }>;
        missing_count: number;
      }>('/admin/zones/delivery-config-status'),
    backfill: (dryRun = false) =>
      apiClient.post<Record<string, any>>('/admin/zones/delivery-config-backfill', { dry_run: dryRun }),
    get: (zoneId: number) => api<Record<string, any>>(`/admin/zones/${zoneId}/delivery-configs`),
    upsert: (zoneId: number, body: Record<string, unknown>) =>
      apiClient.put<Record<string, any>>(`/admin/zones/${zoneId}/delivery-configs`, body),
    reset: (zoneId: number, body: { module: string; delivery_mode: string }) =>
      apiClient.delete(`/admin/zones/${zoneId}/delivery-configs`, body),
  },
};

export const integrationsApi = {
  list: () => api<AdminIntegration[]>('/admin/integrations'),
  goLive: () => api<GoLiveReport>('/admin/integrations/go-live'),
  get: (service: string) => api<AdminIntegrationDetail>(`/admin/integrations/${service}`),
  update: (service: string, body: Record<string, unknown>) =>
    apiClient.put<AdminIntegrationDetail>(`/admin/integrations/${service}`, body),
  test: (service: string) => {
    // The smtp test route sends a real email and therefore requires a
    // recipient body; use sendSmtpTestEmail for that service instead.
    if (service === 'smtp') {
      return Promise.reject(new Error('Use Send Test Email for SMTP.'));
    }
    return apiClient.post<{ message: string }>(`/admin/integrations/${service}/test`);
  },
  sendSmtpTestEmail: (email: string) =>
    apiClient.post<{ recipient: string }>('/admin/integrations/smtp/test', { email }),
  reset: (service: string) => apiClient.delete<{ service: string }>(`/admin/integrations/${service}`),
};

export const webhooksApi = {
  health: () => api<{ events: WebhookEventDefinition[] }>('/webhooks/health'),
  list: () => api<AdminWebhookSubscription[]>('/webhooks/subscriptions'),
  create: (body: { target_url: string; events: string[] }) =>
    apiClient.post<AdminWebhookSubscription>('/webhooks/subscribe', body),
  update: (id: number, body: { target_url?: string; events?: string[]; status?: boolean }) =>
    apiClient.put<AdminWebhookSubscription>(`/webhooks/subscriptions/${id}`, body),
  remove: (id: number) => apiClient.delete(`/webhooks/subscriptions/${id}`),
  ping: (id: number) => apiClient.post<{ dispatched: number }>(`/webhooks/subscriptions/${id}/ping`),
  deliveries: (id: number) => api<WebhookDelivery[]>(`/webhooks/subscriptions/${id}/deliveries`),
};

export interface SupportTicketListParams {
  page?: number;
  per_page?: number;
  status?: string;
  priority?: string;
  reference_type?: string;
  search?: string;
}

export interface SupportTicketUpdate {
  status?: string;
  priority?: string;
  admin_notes?: string;
  internal_note?: string;
  reply?: string;
  refund_id?: number;
}

export const supportTicketsApi = {
  list: (params: SupportTicketListParams = {}) => {
    const qs = new URLSearchParams();
    Object.entries(params).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '') qs.set(k, String(v));
    });
    return api<any>(`/admin/support-tickets${qs.toString() ? `?${qs.toString()}` : ''}`);
  },
  get: (id: number) => api<any>(`/admin/support-tickets/${id}`),
  update: (id: number, body: SupportTicketUpdate) => apiClient.put(`/admin/support-tickets/${id}`, body),
  refund: (id: number, body: { amount: number; reason: string; destination?: string; notes?: string }) =>
    apiClient.post(`/admin/support-tickets/${id}/refund`, body),
};

export const refundsApi = {
  list: (params: { page?: number; per_page?: number; status?: string } = {}) =>
    api<Paginated<AdminOrderRefund>>(`/admin/refunds?${new URLSearchParams(params as any).toString()}`),
  refundCancelledOrder: (orderId: number, body: { amount?: number; reason?: string; notes?: string }) =>
    apiClient.post<AdminOrderRefund>(`/admin/orders/${orderId}/refund`, body),
  approve: (id: number) => apiClient.post(`/admin/refunds/${id}/approve`),
  process: (id: number) => apiClient.post(`/admin/refunds/${id}/process`),
  reject: (id: number) => apiClient.post(`/admin/refunds/${id}/reject`),
};