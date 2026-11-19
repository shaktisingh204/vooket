import { api } from './client';

/** The slice of the public `GET /app-config` payload this app reads. */
export interface AppConfigPayments {
  enabled?: boolean;
  provider?: string | null;
  /** False when no real payment gateway is configured (no Razorpay keys outside local/testing). */
  online_available?: boolean;
}

export interface AppConfig {
  payments?: AppConfigPayments;
}

export const appConfigApi = {
  get: () => api<AppConfig>('/app-config'),
};
