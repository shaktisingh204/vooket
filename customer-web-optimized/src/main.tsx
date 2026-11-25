import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import AppRoutes from '@/app/routes/AppRoutes';
import { AppProviders } from '@/app/providers/app-providers';
import { captureReferralLink } from '@/features/referral/services/referral-api';
import './index.css';

// Refer & Earn links (/?ref=CODE): park the code before the router redirects.
captureReferralLink();

const rootEl = document.getElementById('root')!;

createRoot(rootEl).render(
  <StrictMode>
    <AppProviders>
      <AppRoutes />
    </AppProviders>
  </StrictMode>
);
