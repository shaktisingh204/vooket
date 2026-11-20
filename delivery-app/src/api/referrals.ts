import { api } from './client';
import { normaliseReferrals, type MyReferrals } from '@/lib/referrals';

/** Restaurant referrals of the signed-in delivery partner / rider: code, terms, referred businesses and earnings. */
export const referralsApi = {
  mine: async (): Promise<MyReferrals> => normaliseReferrals(await api<Record<string, unknown>>('/restaurant-referrals')),
};
