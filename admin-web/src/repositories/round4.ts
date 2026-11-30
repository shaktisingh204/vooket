import { api, upload } from '@/lib/api';

export type MerchProduct = {
  id: number;
  sku: string;
  name: string;
  image_url: string | null;
  description: string | null;
  price: string;
  stock: number;
  is_first_time_free: boolean;
  for_party: 'all' | 'vendor' | 'delivery_partner' | 'driver';
  is_active: boolean;
};

export type MerchOrder = {
  id: number;
  order_number: string;
  buyer_type: string;
  buyer_id: number;
  total: string;
  status: string;
  is_complimentary: boolean;
  courier_name: string | null;
  courier_tracking_id: string | null;
  created_at: string;
};

export type VendorSubscriptionPlan = {
  id: number;
  name: string;
  slug: string;
  monthly_price: string;
  annual_price: string | null;
  features: Record<string, unknown> | null;
  is_active: boolean;
};

export type VendorAdCampaign = {
  id: number;
  vendor_id: number;
  type: string;
  budget: string;
  status: string;
  starts_at: string;
  ends_at: string;
  approved_at: string | null;
  vendor?: { business_name: string } | null;
};

export type IncentiveRule = {
  id: number;
  name: string;
  effective_from: string;
  effective_until: string | null;
  zone_id: number | null;
  service: string | null;
  trigger: string;
  threshold: string;
  bonus_amount: string;
  weather_multiplier: string | null;
  festival_multiplier: string | null;
  is_active: boolean;
};

export type PartnerShiftSlot = {
  id: number;
  shift_date: string;
  zone_id: number | null;
  service: string;
  starts_at: string;
  ends_at: string;
  capacity: number;
  slot_fee: string;
  bookings_count?: number;
};

export type CanonicalDish = {
  id: number;
  name: string;
  category_id: number | null;
  veg_type: 'veg' | 'non_veg' | 'egg';
  description: string | null;
};

export type Translation = {
  id: number;
  namespace: string;
  key: string;
  locale: string;
  title: string | null;
  body: string | null;
};

export type VoicePromptAudio = {
  id: number;
  event: string;
  audience: 'all' | 'vendor' | 'delivery_partner' | 'customer' | 'driver';
  locale: string | null;
  label: string;
  audio_url: string;
  duration_ms: number | null;
  sort_order: number;
  is_active: boolean;
};

export type MaskedCallSession = {
  id: number;
  order_id: number | null;
  ride_id: number | null;
  caller_user_id: number | null;
  callee_user_id: number | null;
  provider: string;
  provider_session_id: string;
  proxy_number: string | null;
  status: string;
  started_at: string | null;
  ended_at: string | null;
  duration_seconds: number | null;
};

export type Paginated<T> = { data: T[]; current_page: number; last_page: number; total: number };

export const round4Api = {
  // merch
  listMerchProducts: () => api<{ products: MerchProduct[] }>('/admin/merch/products'),
  createMerchProduct: (body: Partial<MerchProduct>) =>
    api<{ product: MerchProduct }>('/admin/merch/products', { method: 'POST', body }),
  updateMerchProduct: (id: number, body: Partial<MerchProduct>) =>
    api<{ product: MerchProduct }>(`/admin/merch/products/${id}`, { method: 'PUT', body }),
  deactivateMerchProduct: (id: number) =>
    api<{ product: MerchProduct }>(`/admin/merch/products/${id}`, { method: 'DELETE' }),
  listMerchOrders: () => api<{ orders: Paginated<MerchOrder> }>('/admin/merch/orders'),
  updateMerchOrder: (id: number, body: Partial<MerchOrder>) =>
    api<{ order: MerchOrder }>(`/admin/merch/orders/${id}`, { method: 'PUT', body }),

  // subscription
  listPlans: () => api<{ plans: VendorSubscriptionPlan[] }>('/admin/vendor-subscription-plans'),
  createPlan: (body: Partial<VendorSubscriptionPlan>) =>
    api<{ plan: VendorSubscriptionPlan }>('/admin/vendor-subscription-plans', { method: 'POST', body }),
  updatePlan: (id: number, body: Partial<VendorSubscriptionPlan>) =>
    api<{ plan: VendorSubscriptionPlan }>(`/admin/vendor-subscription-plans/${id}`, { method: 'PUT', body }),
  deactivatePlan: (id: number) =>
    api<{ plan: VendorSubscriptionPlan }>(`/admin/vendor-subscription-plans/${id}`, { method: 'DELETE' }),

  // ad campaigns
  listCampaigns: () => api<{ campaigns: Paginated<VendorAdCampaign> }>('/admin/vendor-ad-campaigns'),
  reviewCampaign: (id: number, action: 'approve' | 'reject' | 'pause' | 'resume' | 'complete') =>
    api<{ campaign: VendorAdCampaign }>(`/admin/vendor-ad-campaigns/${id}/review`, { method: 'POST', body: { action } }),

  // incentives
  listIncentives: () => api<{ rules: IncentiveRule[] }>('/admin/incentive-rules'),
  createIncentive: (body: Partial<IncentiveRule>) =>
    api<{ rule: IncentiveRule }>('/admin/incentive-rules', { method: 'POST', body }),
  updateIncentive: (id: number, body: Partial<IncentiveRule>) =>
    api<{ rule: IncentiveRule }>(`/admin/incentive-rules/${id}`, { method: 'PUT', body }),
  deactivateIncentive: (id: number) =>
    api<{ rule: IncentiveRule }>(`/admin/incentive-rules/${id}`, { method: 'DELETE' }),

  // shift slots
  listShiftSlots: () => api<{ slots: PartnerShiftSlot[] }>('/admin/partner-shift-slots'),
  createShiftSlot: (body: Partial<PartnerShiftSlot>) =>
    api<{ slot: PartnerShiftSlot }>('/admin/partner-shift-slots', { method: 'POST', body }),
  deleteShiftSlot: (id: number) =>
    api(`/admin/partner-shift-slots/${id}`, { method: 'DELETE' }),

  // canonical dishes
  listDishes: () => api<{ dishes: CanonicalDish[] }>('/admin/canonical-dishes'),
  createDish: (body: Partial<CanonicalDish>) =>
    api<{ dish: CanonicalDish }>('/admin/canonical-dishes', { method: 'POST', body }),
  deleteDish: (id: number) => api(`/admin/canonical-dishes/${id}`, { method: 'DELETE' }),

  // translations
  listTranslations: (params: { namespace?: string; key?: string; locale?: string } = {}) => {
    const qs = new URLSearchParams(params as Record<string, string>).toString();
    return api<{ translations: Paginated<Translation>; locales: string[] }>(
      `/admin/translations${qs ? `?${qs}` : ''}`,
    );
  },
  upsertTranslation: (body: Partial<Translation>) =>
    api<{ translation: Translation }>('/admin/translations', { method: 'POST', body }),
  deleteTranslation: (id: number) => api(`/admin/translations/${id}`, { method: 'DELETE' }),

  // masked calls
  listMaskedCalls: () => api<{ sessions: Paginated<MaskedCallSession> }>('/admin/masked-calls'),

  // voice prompts (R4-6 audio library — upload multiple clips per event)
  listVoicePrompts: (params: { event?: string; audience?: string; include_inactive?: boolean } = {}) => {
    const qs = new URLSearchParams();
    if (params.event) qs.set('event', params.event);
    if (params.audience) qs.set('audience', params.audience);
    if (params.include_inactive) qs.set('include_inactive', '1');
    const suffix = qs.toString();
    return api<{ audios: VoicePromptAudio[]; audiences: string[] }>(
      `/admin/voice-prompts${suffix ? `?${suffix}` : ''}`,
    );
  },
  uploadVoicePrompts: (fields: { event: string; audience: string; locale?: string; label: string; files: File[] }) => {
    const form = new FormData();
    form.append('event', fields.event);
    form.append('audience', fields.audience);
    if (fields.locale) form.append('locale', fields.locale);
    form.append('label', fields.label);
    fields.files.forEach((f) => form.append('files[]', f));
    return upload<{ audios: VoicePromptAudio[] }>('/admin/voice-prompts', form);
  },
  updateVoicePrompt: (id: number, body: Partial<VoicePromptAudio>) =>
    api<{ audio: VoicePromptAudio }>(`/admin/voice-prompts/${id}`, { method: 'PUT', body }),
  deleteVoicePrompt: (id: number) => api(`/admin/voice-prompts/${id}`, { method: 'DELETE' }),

  // push test (R4-6 diagnostic)
  sendPushTest: (body: { user_id: number; title?: string; body?: string }) =>
    api<{
      user: { id: number; name: string; phone: string };
      tokens: Array<{ provider: string; app_id: string; last_used_at: string | null }>;
      sent_to: number;
      provider_configured: boolean;
    }>('/admin/push-test', { method: 'POST', body }),
};
