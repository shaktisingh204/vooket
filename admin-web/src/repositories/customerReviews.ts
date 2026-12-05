import { api, apiPayload } from '@/lib/api';

export interface AdminCustomerReview {
  id: number;
  rating: number;
  comment: string | null;
  status: 'published' | 'pending' | 'hidden' | 'reported';
  helpful_count: number;
  images: string[];
  created_at: string;
  customer: { id: number; name: string | null; phone: string | null } | null;
  outlet: {
    id: number;
    name: string | null;
    type: 'restaurant' | 'store';
    image: string | null;
  } | null;
  order: {
    id: number;
    order_number: string;
    total_amount: number;
    created_at: string;
  } | null;
}

export interface AdminReviewSummary {
  totals: {
    total_reviews: number;
    average_rating: number;
    positive_reviews: number;
    positive_percent: number;
    reviews_this_month: number;
  };
  trend: { date: string; avg_rating: number; reviews: number }[];
  breakdown: { stars: number; count: number; percent: number }[];
  top_restaurants: {
    id: number;
    name: string;
    image: string | null;
    reviews_count: number;
    avg_rating: number;
  }[];
  window_days: number;
}

export interface ListCustomerReviewsParams {
  page?: number;
  per_page?: number;
  status?: string;
  type?: 'restaurant' | 'store';
  min_rating?: number;
  max_rating?: number;
  search?: string;
}

export const customerReviewsApi = {
  async summary(days = 30): Promise<AdminReviewSummary> {
    return api<AdminReviewSummary>(`/admin/customer-reviews/summary?days=${days}`);
  },
  async list(params: ListCustomerReviewsParams = {}) {
    const qs = new URLSearchParams();
    for (const [k, v] of Object.entries(params)) {
      if (v !== undefined && v !== null && v !== '') qs.set(k, String(v));
    }
    const payload = await apiPayload<AdminCustomerReview[]>(`/admin/customer-reviews?${qs.toString()}`);
    return {
      items: payload.data as AdminCustomerReview[],
      pagination: (payload.meta as { pagination?: { current_page: number; last_page: number; per_page: number; total: number } } | undefined)?.pagination ?? {
        current_page: 1,
        last_page: 1,
        per_page: params.per_page ?? 25,
        total: Array.isArray(payload.data) ? payload.data.length : 0,
      },
    };
  },
  async moderate(id: number, status: AdminCustomerReview['status']) {
    return api(`/admin/customer-reviews/${id}/moderate`, {
      method: 'PUT',
      body: JSON.stringify({ status }),
    });
  },
  async remove(id: number) {
    return api(`/admin/customer-reviews/${id}`, { method: 'DELETE' });
  },
};
