import { api } from '@/lib/api';
import { normaliseReferrals, type MyReferrals } from '@/lib/referrals';

/** The signed-in owner's restaurant referrals: code, terms, referred businesses and earnings. */
export const referralsApi = {
  mine: async (): Promise<MyReferrals> => normaliseReferrals(await api<Record<string, unknown>>('/restaurant-referrals')),
};
