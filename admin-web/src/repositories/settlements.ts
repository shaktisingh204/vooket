import { api, apiClient, apiPayload } from '@/lib/api';
import type {
  AdminSettlementCycle,
  AdminSettlementDetail,
  AdminSettlementFilters,
  AdminSettlementList,
  AdminSettlementRow,
  AdminSettlementSummary,
  SettlementCycleType,
} from '@/typings/settlements';

/** Admin settlement register and settlement cycle (backend: Admin\SettlementController). */
export const settlementsApi = {
  list: async (filters: AdminSettlementFilters = {}): Promise<AdminSettlementList> => {
    const query = new URLSearchParams();
    if (filters.page) query.set('page', String(filters.page));
    if (filters.per_page) query.set('per_page', String(filters.per_page));
    if (filters.status) query.set('status', filters.status);
    if (filters.party_type) query.set('party_type', filters.party_type);
    if (filters.from) query.set('from', filters.from);
    if (filters.to) query.set('to', filters.to);
    if (filters.search) query.set('search', filters.search);
    const qs = query.toString();

    const payload = await apiPayload<AdminSettlementRow[]>(`/admin/settlements${qs ? `?${qs}` : ''}`);
    const rows = Array.isArray(payload.data) ? payload.data : [];
    const meta = (payload.meta ?? {}) as {
      pagination?: AdminSettlementList['pagination'];
      summary?: AdminSettlementSummary;
      cycle?: AdminSettlementCycle;
    };

    return {
      data: rows,
      pagination: meta.pagination ?? { current_page: 1, last_page: 1, per_page: rows.length, total: rows.length },
      summary: meta.summary ?? null,
      cycle: meta.cycle ?? null,
    };
  },
  get: (id: number) => api<AdminSettlementDetail>(`/admin/settlements/${id}`),
  cycle: () => api<AdminSettlementCycle>('/admin/settlements/cycle'),
  updateCycle: (cycle: SettlementCycleType, weekDay?: string | null) =>
    apiClient.put<AdminSettlementCycle>('/admin/settlements/cycle', {
      cycle,
      week_day: cycle === 'weekly' ? weekDay ?? null : null,
    }),
};
