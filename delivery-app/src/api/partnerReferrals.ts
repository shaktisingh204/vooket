import { api } from './client';
import { normalisePartnerReferrals, type MyPartnerReferrals } from '@/lib/partnerReferrals';

/** Partner / rider referrals of the signed-in delivery partner or rider. */
export const partnerReferralsApi = {
  mine: async (): Promise<MyPartnerReferrals> => normalisePartnerReferrals(await api<Record<string, unknown>>('/partner-referrals')),
};
